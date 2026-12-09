<?php

namespace Tests\Feature;

use App\Filament\Widgets\TelecomToday;
use App\Models\Carrier;
use App\Models\TrafficEntry;
use Database\Seeders\CoreSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** The telecom dashboard strip totals the month so far, since usage is logged the morning after. */
class TelecomMonthWidgetTest extends TestCase
{
    use RefreshDatabase;

    public function test_shows_month_to_date_units_not_just_today(): void
    {
        $this->seed([CoreSeeder::class]);
        $this->travelTo('2026-12-09 08:00');
        $this->actingAs($this->makeUser('telecom_ops'));
        $c = Carrier::forceCreate(['name' => 'Ruach Test', 'role' => 'both', 'country' => 'Nigeria', 'currency' => 'USD', 'status' => 'active', 'kyc_status' => 'verified']);
        $log = fn (string $date, float $min) => TrafficEntry::create(['date' => $date, 'customer_carrier_id' => $c->id, 'route_type' => 'tdm', 'destination' => 'Nigeria Mobile MTN',
            'minutes' => $min, 'sell_rate' => 0.03, 'currency' => 'USD']);
        $log('2026-12-07', 1000);
        $log('2026-12-08', 3022.93);
        $log('2026-11-30', 5000); // last month: not counted

        Livewire::test(TelecomToday::class)
            ->assertSee('TDM this month')->assertSee('4,022.93 min')->assertSee('USD 120.69')->assertSee('2 days')
            ->assertDontSee('9,022.93');
    }
}
