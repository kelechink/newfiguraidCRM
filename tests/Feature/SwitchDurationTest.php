<?php

namespace Tests\Feature;

use App\Models\Carrier;
use App\Models\FxRate;
use App\Models\TrafficEntry;
use App\Services\TelecomUsage;
use Database\Seeders\CoreSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Usage is typed exactly as the switch shows it (min:sec), kept to the second, and invoiced to match the switch. */
class SwitchDurationTest extends TestCase
{
    use RefreshDatabase;

    public function test_parses_switch_durations_and_decimals(): void
    {
        $this->assertEqualsWithDelta(3022.9333, TelecomUsage::parseDuration('3022:56'), 0.00005);
        $this->assertEqualsWithDelta(3022.9333, TelecomUsage::parseDuration('50:22:56'), 0.00005);
        $this->assertEqualsWithDelta(1861.62, TelecomUsage::parseDuration('1,861.62'), 0.00005);
        $this->assertSame(250.0, TelecomUsage::parseDuration(250));
        $this->assertNull(TelecomUsage::parseDuration(''));
        $this->assertSame('20,197:16', TelecomUsage::clock(20197.2667));
        $this->expectException(\InvalidArgumentException::class);
        TelecomUsage::parseDuration('3022:56 min');
    }

    public function test_ruach_week_typed_from_the_switch_matches_the_switch_to_the_cent(): void
    {
        $this->seed([CoreSeeder::class]);
        FxRate::create(['currency' => 'USD', 'date' => '2026-12-01', 'ngn_per_unit' => 1530, 'basis' => 'parallel', 'status' => 'accepted']);
        $c = Carrier::forceCreate(['name' => 'Ruach Test', 'role' => 'both', 'country' => 'Nigeria', 'currency' => 'USD', 'status' => 'active', 'kyc_status' => 'verified', 'billing_mode' => 'postpaid']);
        // The DUR column of the switch's traffic summary for 8–15 Dec 2026.
        $dur = ['08' => '3022:56', '09' => '1861:37', '10' => '1957:57', '11' => '3104:57', '12' => '2418:41', '13' => '2882:22', '14' => '2056:07', '15' => '2892:39'];
        foreach ($dur as $day => $d) {
            TrafficEntry::create(['date' => "2026-12-$day", 'customer_carrier_id' => $c->id, 'route_type' => 'tdm', 'destination' => 'Nigeria Mobile MTN',
                'minutes' => $d, 'sell_rate' => 0.03, 'buy_rate' => 0.017, 'currency' => 'USD']);
        }

        $this->assertSame('20,197:16', TelecomUsage::clock((float) TrafficEntry::sum('minutes')));
        $this->assertSame('3,022:56', TrafficEntry::whereDate('date', '2026-12-08')->first()->clock());

        $inv = app(TelecomUsage::class)->generateInvoices([$c->id], '2026-12-15', $this->makeUser('telecom_head'), 3, '2026-12-08')->first();
        $this->assertEqualsWithDelta(605.92, (float) $inv->subtotal, 0.001);
        // Ruach is Nigerian, so 7.5% VAT applies even on a USD invoice.
        $this->assertEqualsWithDelta(45.44, (float) $inv->vat, 0.001);
        $this->assertEqualsWithDelta(651.36, (float) $inv->total, 0.001);
        $this->assertStringContainsString('20,197:16 (20,197.27 min) @ 0.03', $inv->lines->first()->description);
        $this->assertStringContainsString('8–15 Dec 2026', $inv->lines->first()->description);
    }

    public function test_foreign_carriers_are_not_charged_vat_on_usd_invoices(): void
    {
        $this->seed([CoreSeeder::class]);
        FxRate::create(['currency' => 'USD', 'date' => '2026-12-01', 'ngn_per_unit' => 1530, 'basis' => 'parallel', 'status' => 'accepted']);
        $c = Carrier::forceCreate(['name' => 'Ghana Test', 'role' => 'both', 'country' => 'Ghana', 'currency' => 'USD', 'status' => 'active', 'kyc_status' => 'verified', 'billing_mode' => 'postpaid']);
        TrafficEntry::create(['date' => '2026-12-08', 'customer_carrier_id' => $c->id, 'route_type' => 'tdm', 'destination' => 'Nigeria Mobile MTN', 'minutes' => '100:00', 'sell_rate' => 0.03, 'buy_rate' => 0.017, 'currency' => 'USD']);

        $inv = app(TelecomUsage::class)->generateInvoices([$c->id], '2026-12-15', $this->makeUser('telecom_head'))->first();
        $this->assertEquals(0, (float) $inv->vat);
        $this->assertEqualsWithDelta(3.0, (float) $inv->total, 0.001);
    }
}
