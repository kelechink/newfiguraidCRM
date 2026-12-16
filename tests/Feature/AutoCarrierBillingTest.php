<?php

namespace Tests\Feature;

use App\Filament\Resources\Invoices\Pages\EditInvoice;
use App\Models\Carrier;
use App\Models\FxRate;
use App\Models\Invoice;
use App\Models\TrafficEntry;
use App\Services\CarrierBilling;
use App\Services\InvoiceDelivery;
use Carbon\CarbonImmutable;
use Database\Seeders\CoreSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\Event;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

/** 7/3 cycle invoices are created the day after the cycle, checked against the switch, then emailed to the carrier. */
class AutoCarrierBillingTest extends TestCase
{
    use RefreshDatabase;

    private Carrier $ruach;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CoreSeeder::class]);
        FxRate::create(['currency' => 'USD', 'date' => '2026-12-01', 'ngn_per_unit' => 1530, 'basis' => 'parallel', 'status' => 'accepted']);
        $this->ruach = Carrier::forceCreate(['name' => 'Ruach Test', 'role' => 'customer', 'country' => 'Nigeria', 'currency' => 'USD', 'status' => 'active', 'kyc_status' => 'verified',
            'billing_mode' => 'postpaid', 'billing_cycle' => '7/3', 'cycle_anchor' => '2026-12-16', 'billing_email' => 'finance@ruach.test', 'billing_cc' => 'noc@ruach.test, finance@ruach.test', 'auto_invoice' => true]);
        foreach (['2026-12-16' => '2000:30', '2026-12-19' => '1000:00', '2026-12-22' => '500:15', '2026-12-23' => '999:00'] as $day => $dur) {
            TrafficEntry::create(['date' => $day, 'customer_carrier_id' => $this->ruach->id, 'route_type' => 'tdm', 'destination' => 'Nigeria Mobile MTN', 'minutes' => $dur, 'sell_rate' => 0.03, 'buy_rate' => 0.017, 'currency' => 'USD']);
        }
    }

    private function closeOn(string $at): Invoice
    {
        $this->travelTo(CarbonImmutable::parse($at));
        app(CarrierBilling::class)->closeCycles();

        return Invoice::where('carrier_id', $this->ruach->id)->latest()->firstOrFail();
    }

    public function test_cycle_is_invoiced_the_next_morning_and_waits_for_a_switch_check(): void
    {
        $reviewer = $this->makeUser('telecom_head');
        $inv = $this->closeOn('2026-12-23 01:10');

        $this->assertSame('draft', $inv->status);
        $this->assertSame('pending', $inv->review_status);
        $this->assertSame('2026-12-23 12:00', $inv->review_due_at->format('Y-m-d H:i'));
        $this->assertSame('2026-12-26', $inv->due_date->toDateString());
        $this->assertEqualsWithDelta(3500.75 * 0.03, (float) $inv->subtotal, 0.01); // 16–22 Dec only; the 23rd is next cycle
        $this->assertEqualsWithDelta(round(105.02 * 0.075, 2), (float) $inv->vat, 0.01); // Nigerian customer
        $this->assertStringContainsString('3,500:45', $inv->lines->first()->description);
        $this->assertSame(1, $reviewer->notifications()->where('data->title', "Verify {$inv->number} against the switch")->count());
        $this->assertNull(TrafficEntry::whereDate('date', '2026-12-23')->value('invoice_id'));
    }

    public function test_nothing_is_sent_when_the_switch_differs_and_approval_emails_the_pdf(): void
    {
        $inv = $this->closeOn('2026-12-23 01:10');
        $by = $this->makeUser('telecom_head');
        $sent = [];
        Event::listen(MessageSent::class, function ($e) use (&$sent) { $sent[] = $e->message; });
        $d = InvoiceDelivery::draft($inv);
        $this->assertSame('finance@ruach.test', $d['to']);
        $this->assertSame('noc@ruach.test', $d['cc']);

        try {
            app(InvoiceDelivery::class)->approveAndSend($inv, $by, $d + ['switch_duration' => '3500:50', 'switch_amount' => 105.02]);
            $this->fail('should refuse');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Units differ', $e->getMessage());
        }
        $this->assertCount(0, $sent);
        $this->assertSame('draft', $inv->fresh()->status);

        app(InvoiceDelivery::class)->approveAndSend($inv, $by, $d + ['switch_duration' => '3500:45', 'switch_amount' => 105.02]);

        $this->assertCount(1, $sent);
        $msg = $sent[0];
        $this->assertSame('finance@ruach.test', $msg->getTo()[0]->getAddress());
        $this->assertSame('noc@ruach.test', $msg->getCc()[0]->getAddress());
        $this->assertSame("{$inv->number}.pdf", $msg->getAttachments()[0]->getFilename());
        $inv->refresh();
        $this->assertSame(['sent', 'approved', $by->id], [$inv->status, $inv->review_status, $inv->verified_by_id]);
        $this->assertNotNull($inv->emailed_at);
        $this->expectException(RuntimeException::class);
        app(InvoiceDelivery::class)->approveAndSend($inv, $by, $d + ['switch_duration' => '3500:45', 'switch_amount' => 105.02]);
    }

    public function test_naira_settlement_converts_then_adds_vat(): void
    {
        $this->ruach->forceFill(['settle_currency' => 'NGN'])->save();
        $inv = $this->closeOn('2026-12-23 01:10');

        $this->assertSame(['NGN', 'USD'], [$inv->currency, $inv->source_currency]);
        $this->assertEqualsWithDelta(1530, (float) $inv->source_rate, 0.001);
        $this->assertEqualsWithDelta(45.9, (float) $inv->lines->first()->unit_price, 0.0001);
        $this->assertEqualsWithDelta(round(3500.75 * 45.9, 2), (float) $inv->subtotal, 0.01);
        $this->assertEqualsWithDelta(round(round(3500.75 * 45.9, 2) * 0.075, 2), (float) $inv->vat, 0.01);
        $this->assertStringContainsString('NGN 45.9 (USD 0.03 at 1,530.00)', $inv->lines->first()->description);

        // A newer rate at approval re-prices the invoice.
        Event::fake([MessageSent::class]);
        app(InvoiceDelivery::class)->approveAndSend($inv, $this->makeUser('telecom_head'), InvoiceDelivery::draft($inv) + ['switch_duration' => '3500:45', 'switch_amount' => 105.02, 'rate' => 1540]);
        $this->assertEqualsWithDelta(round(3500.75 * 46.2, 2), (float) $inv->fresh()->subtotal, 0.01);
    }

    public function test_reminders_and_overdue_warning(): void
    {
        $inv = $this->closeOn('2026-12-23 01:10');
        $admin = $this->makeUser('admin');

        $this->assertSame(1, app(InvoiceDelivery::class)->remind(CarbonImmutable::parse('2026-12-23 11:05')));
        $this->assertSame(1, $admin->notifications()->where('data->title', "Last hour: verify {$inv->number} against the switch")->count());
        app(InvoiceDelivery::class)->remind(CarbonImmutable::parse('2026-12-23 12:05'));
        $this->assertSame(1, $admin->notifications()->where('data->title', "OVERDUE: {$inv->number} not yet sent")->count());
    }

    public function test_invoice_page_offers_verify_and_send(): void
    {
        $inv = $this->closeOn('2026-12-23 01:10');
        $this->actingAs($this->makeUser('super_admin'));

        Livewire::test(EditInvoice::class, ['record' => $inv->id])->assertActionVisible('verifySend');
    }
}
