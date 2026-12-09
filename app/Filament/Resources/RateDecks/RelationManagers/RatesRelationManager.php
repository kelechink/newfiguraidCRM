<?php

namespace App\Filament\Resources\RateDecks\RelationManagers;

use App\Authz\Access;
use App\Models\RateDeck;
use App\Services\RateDeckService;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/**
 * Review and adjust a deck's rates before approval. Sell decks show cost and margin to margin holders only.
 * Rates can also be typed in by hand ("Add rate", "Add several prefixes") for carriers that send rates by
 * email or chat rather than as a file.
 */
class RatesRelationManager extends RelationManager
{
    protected static string $relationship = 'rates';

    public function form(Schema $schema): Schema
    {
        return $schema->components([TextInput::make('rate')->label('Rate per minute / message')->numeric()->required()]);
    }

    public function table(Table $table): Table
    {
        $deck = $this->getOwnerRecord();
        $showCost = $deck->direction === 'sell' && Access::can(auth()->user(), 'telecom.margins');
        $cost = $showCost ? RateDeckService::bestBuy($deck->rates()->pluck('prefix')->all(), $deck->currency, $deck->route_type) : [];
        $editable = fn () => self::canEditRates($deck);

        return $table->defaultSort('destination')->columns([
            TextColumn::make('destination')->searchable(),
            TextColumn::make('prefix')->searchable(),
            TextColumn::make('rate')->numeric(6),
            TextColumn::make('cost')->label('Best buy')->state(fn ($record) => isset($cost[$record->prefix]) ? round($cost[$record->prefix], 6) : '—')->visible($showCost),
            TextColumn::make('margin')->label('Margin')->visible($showCost)
                ->state(fn ($record) => isset($cost[$record->prefix]) && $record->rate > 0 ? round(($record->rate - $cost[$record->prefix]) / $record->rate * 100, 2).'%' : '—')
                ->color(fn ($record) => isset($cost[$record->prefix]) && $record->rate < $cost[$record->prefix] ? 'danger' : null),
            TextColumn::make('increment')->label('Increment')->state(fn ($record) => $record->increment_first.'/'.$record->increment_next),
            TextColumn::make('effective_from')->date(),
        ])->headerActions([
            Action::make('addRate')->label('Add rate')->icon('heroicon-o-plus')->visible($editable)
                ->modalHeading('Add a rate')
                ->schema(fn () => [
                    TextInput::make('destination')->required()->maxLength(120)->placeholder('Nigeria Mobile MTN'),
                    TextInput::make('prefix')->label('Prefix (country code first, digits only)')->required()->regex('/^\d{1,16}$/')->placeholder('234803'),
                    ...self::rateFields($deck),
                ])
                ->action(function (array $data) use ($deck) {
                    $added = self::addRates($deck, $data, [$data['prefix']]);
                    Notification::make()->title($added ? 'Rate added' : 'That prefix is already in this deck')->{$added ? 'success' : 'warning'}()->send();
                }),
            Action::make('addPrefixes')->label('Add several prefixes')->icon('heroicon-o-queue-list')->color('gray')->visible($editable)
                ->modalHeading('Add one rate for several prefixes')
                ->modalDescription('For a destination with many prefixes at the same price, such as all MTN Nigeria numbers.')
                ->schema(fn () => [
                    TextInput::make('destination')->required()->maxLength(120)->placeholder('Nigeria Mobile MTN'),
                    Textarea::make('prefixes')->label('Prefixes')->required()->rows(4)
                        ->helperText('Separate with commas, spaces or new lines, e.g. 234703, 234706, 234803.')
                        ->rule(fn () => function (string $attribute, $value, \Closure $fail) {
                            $list = self::parsePrefixes((string) $value);
                            if (! $list) {
                                $fail('Enter at least one prefix.');
                            } elseif ($bad = array_filter($list, fn ($p) => ! preg_match('/^\d{1,16}$/', $p))) {
                                $fail('Prefixes must be digits only (up to 16): '.implode(', ', array_slice($bad, 0, 5)));
                            }
                        }),
                    ...self::rateFields($deck),
                ])
                ->action(function (array $data) use ($deck) {
                    $list = self::parsePrefixes($data['prefixes']);
                    $added = self::addRates($deck, $data, $list);
                    $skipped = count($list) - $added;
                    Notification::make()->success()->title($added.' '.str('rate')->plural($added).' added')
                        ->body($skipped ? $skipped.' already in this deck and left unchanged.' : null)->send();
                }),
        ])->recordActions([
            EditAction::make()->visible($editable)->after(fn () => self::revalidate($deck)),
            DeleteAction::make()->visible($editable)->after(fn () => self::revalidate($deck)),
        ]);
    }

    /** Rates can be changed only while the deck is a draft or blocked, by someone who can edit routes. */
    public static function canEditRates(RateDeck $deck): bool
    {
        return in_array($deck->status, ['draft', 'blocked']) && Access::can(auth()->user(), 'telecom.routes', 'edit');
    }

    /** @return list<string> unique digit strings, in the order typed */
    public static function parsePrefixes(string $text): array
    {
        $parts = preg_split('/[\s,;]+/', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_unique(array_map(fn ($p) => ltrim($p, '+'), $parts)));
    }

    /**
     * Add one rate per prefix to the deck, filling carrier, direction, route type and currency from the deck.
     * Prefixes already in the deck are skipped. Returns how many were added.
     */
    public static function addRates(RateDeck $deck, array $data, array $prefixes): int
    {
        if (! self::canEditRates($deck)) {
            return 0;
        }
        $existing = $deck->rates()->whereIn('prefix', $prefixes)->pluck('prefix')->all();
        $added = 0;
        foreach (array_diff($prefixes, $existing) as $prefix) {
            $deck->rates()->create([
                'carrier_id' => $deck->carrier_id, 'direction' => $deck->direction, 'route_type' => $deck->route_type,
                'destination' => mb_substr($data['destination'], 0, 120), 'prefix' => (string) $prefix, 'rate' => $data['rate'],
                'currency' => $deck->currency, 'effective_from' => $data['effective_from'] ?? $deck->effective_from,
                'increment_first' => (int) $data['increment_first'], 'increment_next' => (int) $data['increment_next'],
            ]);
            $added++;
        }
        if ($added) {
            self::revalidate($deck);
        }

        return $added;
    }

    /** Re-run the margin checks so the deck's findings match its rates. */
    public static function revalidate(RateDeck $deck): void
    {
        $deck->forceFill(['validation' => app(RateDeckService::class)->validate($deck)])->save();
    }

    private static function rateFields(RateDeck $deck): array
    {
        $carrier = $deck->carrier;

        return [
            TextInput::make('rate')->label('Rate per minute / message ('.$deck->currency.')')->numeric()->required()->minValue(0)->step('0.000001'),
            DatePicker::make('effective_from')->required()->default($deck->effective_from),
            TextInput::make('increment_first')->label('Increment first (seconds)')->integer()->required()->minValue(0)->maxValue(255)->default($carrier?->increment_first ?? 60),
            TextInput::make('increment_next')->label('Increment next (seconds)')->integer()->required()->minValue(0)->maxValue(255)->default($carrier?->increment_next ?? 60),
        ];
    }
}
