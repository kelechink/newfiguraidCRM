<?php

namespace Tests\Feature;

use App\Filament\Pages\FinanceDashboard;
use App\Models\BusinessUnit;
use App\Models\Carrier;
use App\Models\FxRate;
use App\Models\Invoice;
use App\Models\TrafficEntry;
use Database\Seeders\CoreSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** "Unbilled usage" on the finance overview: usage not yet on a sent invoice, in naira. */
class UnbilledUsageTest extends TestCase
{
    use RefreshDatabase;

    public function test_counts_usage_with_no_invoice_or_a_draft_invoice_but_not_a_sent_one(): void
    {
        $this->seed([CoreSeeder::class]);
        FxRate::create(['currency' => 'USD', 'date' => '2026-12-01', 'ngn_per_unit' => 1500, 'basis' => 'parallel', 'status' => 'accepted']);
        $carrier = Carrier::forceCreate(['name' => 'Ruach Test', 'role' => 'both', 'country' => 'Nigeria', 'currency' => 'USD', 'status' => 'active', 'kyc_status' => 'verified']);
        $unit = BusinessUnit::where('code', 'TELECOM')->value('id');
        $invoice = fn (string $status) => Invoice::forceCreate(['unit_id' => $unit, 'number' => 'T-'.$status, 'carrier_id' => $carrier->id, 'currency' => 'USD', 'fx_rate' => 1500,
            'issue_date' => '2026-12-08', 'due_date' => '2026-12-11', 'total' => 30, 'status' => $status]);
        $usage = fn (?string $invoiceId) => TrafficEntry::create(['date' => '2026-12-08', 'customer_carrier_id' => $carrier->id, 'route_type' => 'tdm', 'destination' => 'Nigeria Mobile MTN',
            'minutes' => 1000, 'sell_rate' => 0.03, 'buy_rate' => 0.017, 'currency' => 'USD', 'invoice_id' => $invoiceId]);

        $usage(null);                          // $30 not invoiced
        $usage($invoice('draft')->id);         // $30 on a draft
        $usage($invoice('sent')->id);          // $30 already owed to us, not unbilled

        $this->assertEqualsWithDelta(60 * 1500, FinanceDashboard::unbilledUsage(), 0.01);
    }
}
