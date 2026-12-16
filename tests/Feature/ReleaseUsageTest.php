<?php

namespace Tests\Feature;

use App\Models\Carrier;
use App\Models\Invoice;
use App\Models\TrafficEntry;
use App\Services\TelecomUsage;
use Database\Seeders\CoreSeeder;
use App\Models\FxRate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Deleting or voiding an invoice frees its usage to be corrected and invoiced again. */
class ReleaseUsageTest extends TestCase
{
    use RefreshDatabase;

    private Carrier $carrier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CoreSeeder::class]);
        FxRate::create(['currency' => 'USD', 'date' => today()->subMonth()->toDateString(), 'ngn_per_unit' => 1500, 'basis' => 'parallel', 'status' => 'accepted']);
        $this->carrier = Carrier::forceCreate(['name' => 'Ruach Test', 'role' => 'both', 'country' => 'Nigeria', 'currency' => 'USD', 'status' => 'active', 'kyc_status' => 'verified', 'billing_mode' => 'postpaid']);
    }

    private function invoiceUsage(): Invoice
    {
        TrafficEntry::create(['date' => today()->subDay(), 'customer_carrier_id' => $this->carrier->id, 'route_type' => 'tdm', 'destination' => 'Nigeria Mobile MTN', 'sell_rate' => 0.03, 'buy_rate' => 0.017, 'currency' => 'USD', 'minutes' => 1000]);

        return app(TelecomUsage::class)->generateInvoices([$this->carrier->id], today()->toDateString(), $this->makeUser('telecom_head'))->first();
    }

    public function test_deleting_an_invoice_frees_its_usage(): void
    {
        $inv = $this->invoiceUsage();
        $this->assertSame(0, TrafficEntry::whereNull('invoice_id')->count());

        $inv->delete();

        $this->assertSame(1, TrafficEntry::whereNull('invoice_id')->count());
        $again = app(TelecomUsage::class)->generateInvoices([$this->carrier->id], today()->toDateString(), $this->makeUser('telecom_head'));
        $this->assertCount(1, $again);
    }

    public function test_voiding_an_invoice_frees_its_usage(): void
    {
        $inv = $this->invoiceUsage();
        $inv->forceFill(['status' => 'void'])->save();

        $this->assertSame(1, TrafficEntry::whereNull('invoice_id')->count());
    }

    public function test_repair_command_frees_usage_left_on_deleted_invoices(): void
    {
        $inv = $this->invoiceUsage();
        Invoice::withoutEvents(fn () => $inv->delete());
        $kept = $this->invoiceUsage();
        $this->assertSame(0, TrafficEntry::whereNull('invoice_id')->count());

        $this->artisan('telecom:release-usage')->expectsOutputToContain('1 usage entry freed')->assertSuccessful();

        $this->assertSame(1, TrafficEntry::whereNull('invoice_id')->count());
        $this->assertSame(1, TrafficEntry::where('invoice_id', $kept->id)->count());
    }

    public function test_invoices_can_be_generated_for_a_chosen_date_range(): void
    {
        foreach ([10, 5, 3] as $daysAgo) {
            TrafficEntry::create(['date' => today()->subDays($daysAgo), 'customer_carrier_id' => $this->carrier->id, 'route_type' => 'tdm', 'destination' => 'Nigeria Mobile MTN', 'sell_rate' => 0.03, 'buy_rate' => 0.017, 'currency' => 'USD', 'minutes' => 100]);
        }
        $usage = app(TelecomUsage::class);
        $from = today()->subDays(6)->toDateString();
        $to = today()->subDays(3)->toDateString();

        $this->assertEqualsWithDelta(200, $usage->uninvoiced($to, $from)->first()['minutes'], 0.01);
        $inv = $usage->generateInvoices([$this->carrier->id], $to, $this->makeUser('telecom_head'), 2, $from)->first();

        $this->assertEqualsWithDelta(200, (float) $inv->lines->sum('quantity'), 0.01);
        $this->assertSame(today()->addDays(2)->toDateString(), $inv->due_date->toDateString());
        $this->assertSame(1, TrafficEntry::whereNull('invoice_id')->count());
    }

    public function test_invoice_pdf_shows_where_to_pay(): void
    {
        $inv = $this->invoiceUsage();
        \App\Models\BankAccount::create(['name' => 'Figuraid Ltd.', 'bank' => 'Test Bank', 'account_number' => '0000000000', 'currency' => 'NGN', 'opening_balance' => 0]);

        $html = view('pdf.invoice', ['q' => $inv->load('lines', 'unit', 'carrier')])->render();

        $this->assertStringContainsString('Pay to', $html);
        $this->assertStringContainsString('Test Bank', $html);
        $this->assertStringContainsString($inv->number.' as the reference', $html);
    }
}
