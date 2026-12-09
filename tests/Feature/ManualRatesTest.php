<?php

namespace Tests\Feature;

use App\Filament\Resources\RateDecks\Pages\EditRateDeck;
use App\Filament\Resources\RateDecks\RelationManagers\RatesRelationManager;
use App\Models\Carrier;
use App\Models\RateDeck;
use Database\Seeders\CoreSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** Rates typed in by hand on a rate deck, for carriers that send rates by email or chat instead of a file. */
class ManualRatesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CoreSeeder::class]);
    }

    private function deck(string $status = 'draft'): RateDeck
    {
        $carrier = Carrier::forceCreate(['name' => 'Ruach Test', 'role' => 'both', 'country' => 'Nigeria', 'currency' => 'USD', 'status' => 'active', 'kyc_status' => 'verified',
            'increment_first' => 0, 'increment_next' => 0]);

        return RateDeck::forceCreate(['carrier_id' => $carrier->id, 'direction' => 'sell', 'route_type' => 'tdm', 'name' => 'MTN TDM', 'currency' => 'USD',
            'effective_from' => '2026-12-08', 'source' => 'manual', 'status' => $status]);
    }

    private function manager(RateDeck $deck)
    {
        return Livewire::test(RatesRelationManager::class, ['ownerRecord' => $deck, 'pageClass' => EditRateDeck::class]);
    }

    public function test_adds_one_rate_with_deck_details_filled_in(): void
    {
        $this->actingAs($this->makeUser('telecom_ops'));
        $deck = $this->deck();
        $this->manager($deck)->callTableAction('addRate', null, ['destination' => 'Nigeria Mobile MTN', 'prefix' => '234803', 'rate' => 0.03,
            'effective_from' => '2026-12-08', 'increment_first' => 0, 'increment_next' => 0])->assertHasNoTableActionErrors();

        $rate = $deck->rates()->first();
        $this->assertSame('234803', $rate->prefix);
        $this->assertEqualsWithDelta(0.03, (float) $rate->rate, 1e-9);
        $this->assertSame(['sell', 'tdm', 'USD', $deck->carrier_id, 0, 0], [$rate->direction, $rate->route_type, $rate->currency, $rate->carrier_id, $rate->increment_first, $rate->increment_next]);
        $this->assertSame(1, $deck->fresh()->validation['rows']);
    }

    public function test_adds_many_prefixes_at_one_rate_and_skips_duplicates(): void
    {
        $this->actingAs($this->makeUser('telecom_ops'));
        $deck = $this->deck();
        $deck->rates()->create(['carrier_id' => $deck->carrier_id, 'direction' => 'sell', 'route_type' => 'tdm', 'destination' => 'MTN', 'prefix' => '234803',
            'rate' => 0.05, 'currency' => 'USD', 'effective_from' => '2026-12-08']);

        $this->manager($deck)->callTableAction('addPrefixes', null, ['destination' => 'Nigeria Mobile MTN', 'prefixes' => "2347025, 234703\n+234803 234803; 234916",
            'rate' => 0.03, 'effective_from' => '2026-12-08', 'increment_first' => 0, 'increment_next' => 0])->assertHasNoTableActionErrors();

        $this->assertEqualsCanonicalizing(['2347025', '234703', '234803', '234916'], $deck->rates()->pluck('prefix')->all());
        $this->assertEqualsWithDelta(0.05, (float) $deck->rates()->where('prefix', '234803')->value('rate'), 1e-9); // existing line untouched
    }

    public function test_rejects_non_digit_prefixes(): void
    {
        $this->actingAs($this->makeUser('telecom_ops'));
        $deck = $this->deck();
        $this->manager($deck)->callTableAction('addPrefixes', null, ['destination' => 'MTN', 'prefixes' => '234803, 0803-ABC', 'rate' => 0.03,
            'effective_from' => '2026-12-08', 'increment_first' => 0, 'increment_next' => 0])->assertHasTableActionErrors(['prefixes']);
        $this->assertSame(0, $deck->rates()->count());
    }

    public function test_active_decks_cannot_be_changed(): void
    {
        $this->actingAs($this->makeUser('telecom_ops'));
        $deck = $this->deck('active');
        $this->assertFalse(RatesRelationManager::canEditRates($deck));
        $this->assertSame(0, RatesRelationManager::addRates($deck, ['destination' => 'MTN', 'rate' => 0.03, 'increment_first' => 0, 'increment_next' => 0], ['234803']));
        $this->manager($deck)->assertTableActionHidden('addRate')->assertTableActionHidden('addPrefixes');
    }

    public function test_parses_prefix_lists(): void
    {
        $this->assertSame(['234703', '234706', '234803'], RatesRelationManager::parsePrefixes(" 234703,234706\n+234803 ; 234703 "));
    }
}
