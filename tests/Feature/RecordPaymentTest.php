<?php

namespace Tests\Feature;

use App\Filament\Resources\Invoices\Pages\EditInvoice;
use App\Models\Carrier;
use App\Models\Expense;
use App\Models\FxRate;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\TrafficEntry;
use App\Services\InvoiceService;
use App\Services\TelecomUsage;
use Carbon\CarbonImmutable;
use Database\Seeders\CoreSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** Money received against an invoice, including naira for a USD invoice and fees the payer deducted. */
class RecordPaymentTest extends TestCase
{
    use RefreshDatabase;

    private function ruachInvoice(): Invoice
    {
        $this->seed([CoreSeeder::class]);
        FxRate::create(['currency' => 'USD', 'date' => '2026-12-01', 'ngn_per_unit' => 1530, 'basis' => 'parallel', 'status' => 'accepted']);
        $c = Carrier::forceCreate(['name' => 'Ruach Test', 'role' => 'customer', 'country' => 'Ghana', 'currency' => 'USD', 'status' => 'active', 'kyc_status' => 'verified', 'billing_mode' => 'postpaid']);
        TrafficEntry::create(['date' => '2026-12-08', 'customer_carrier_id' => $c->id, 'route_type' => 'tdm', 'destination' => 'Nigeria Mobile MTN', 'minutes' => '15248:30', 'sell_rate' => 0.03, 'buy_rate' => 0.017, 'currency' => 'USD']);

        return app(TelecomUsage::class)->generateInvoices([$c->id], '2026-12-13', $this->makeUser('telecom_head'))->first();
    }

    public function test_naira_payment_at_agreed_rate_with_accepted_fees_settles_the_usd_invoice(): void
    {
        $inv = $this->ruachInvoice();
        $this->assertEqualsWithDelta(457.46, (float) $inv->total, 0.001);

        $res = InvoiceService::recordPayment($inv, $this->makeUser('finance'), 684268, 'NGN', 1500, 0, true, 'UBA-1000042612', 'bank', CarbonImmutable::parse('2026-12-18 20:01'));

        $inv->refresh();
        $this->assertSame('paid', $inv->status);
        $this->assertEqualsWithDelta(457.46, (float) $inv->amount_paid, 0.001);
        $this->assertEqualsWithDelta(1500, (float) $inv->fx_rate, 0.001);
        $p = Payment::sole();
        $this->assertEqualsWithDelta(456.18, (float) $p->amount, 0.001);
        $this->assertEqualsWithDelta(684268, (float) $p->amount_ngn, 0.001);
        $this->assertEqualsWithDelta(1922, $res['fees_ngn'], 0.001); // 457.46 × 1,500 − 684,268
        $fee = Expense::sole();
        $this->assertSame(['paid', 'NGN'], [$fee->status, $fee->currency]);
        $this->assertEqualsWithDelta(1922, (float) $fee->amount_ngn, 0.001);
    }

    public function test_partial_payment_without_fees_leaves_a_balance(): void
    {
        $inv = $this->ruachInvoice();
        InvoiceService::recordPayment($inv, $this->makeUser('finance'), 300, 'USD', null, 0, false, 'WIRE-1', 'bank', CarbonImmutable::parse('2026-12-18'));

        $inv->refresh();
        $this->assertSame('part_paid', $inv->status);
        $this->assertEqualsWithDelta(300, (float) $inv->amount_paid, 0.001);
        $this->assertSame(0, Expense::count());
    }

    public function test_naira_payment_needs_a_rate(): void
    {
        $inv = $this->ruachInvoice();
        $this->expectException(\RuntimeException::class);
        InvoiceService::recordPayment($inv, $this->makeUser('finance'), 684268, 'NGN', null, 0, true, 'X', 'bank', CarbonImmutable::now());
    }

    public function test_invoice_page_offers_record_payment(): void
    {
        $inv = $this->ruachInvoice();
        $this->actingAs($this->makeUser('super_admin'));
        Livewire::test(EditInvoice::class, ['record' => $inv->id])->assertActionVisible('recordPayment');
    }

    public function test_customer_link_and_pdf_show_the_payment(): void
    {
        $inv = $this->ruachInvoice();
        $this->get('/q/'.$inv->public_token)->assertOk()->assertSee('PAYMENT DUE');

        InvoiceService::recordPayment($inv, $this->makeUser('finance'), 684268, 'NGN', 1500, 0, true, 'UBA-100004261218190136181247990290', 'bank', CarbonImmutable::parse('2026-12-18 20:01'));

        $this->get('/q/'.$inv->public_token)->assertOk()
            ->assertSee('PAID')->assertSee('Payment received in full on 18 Dec 2026')
            ->assertSee('…990290')->assertDontSee('100004261218190136181247990290')
            ->assertSee('₦684,268.00 at ₦1,500.00/USD', false)->assertSee('USD 0.00', false);
        $html = view('pdf.invoice', ['q' => $inv->fresh()->load('lines', 'unit', 'carrier')])->render();
        $this->assertStringContainsString('Payment received in full', $html);
    }
}
