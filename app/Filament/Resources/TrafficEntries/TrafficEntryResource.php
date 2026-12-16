<?php

namespace App\Filament\Resources\TrafficEntries;

use App\Authz\Access;
use App\Filament\Resources\TrafficEntries\Pages\ManageTrafficEntries;
use App\Models\Carrier;
use App\Models\Rate;
use App\Models\TrafficEntry;
use App\Services\TelecomUsage;
use BackedEnum;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Usage per customer per day. Pick the customer and route type, then a destination from their active sell deck:
 * the going rate fills in, revenue and cost are calculated by the system, and a different rate needs a reason.
 */
class TrafficEntryResource extends Resource
{
    use \App\Filament\Concerns\Scoped;

    protected static string $module = 'telecom.traffic';

    protected static array $ownColumns = ['entered_by_id'];

    protected static ?string $unitColumn = null;

    protected static string|\UnitEnum|null $navigationGroup = 'Telecom';

    protected static ?int $navigationSort = 3;

    protected static ?string $navigationLabel = 'Usage entries';

    protected static ?string $modelLabel = 'usage entry';

    protected static ?string $model = TrafficEntry::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-chart-bar';

    protected static ?string $recordTitleAttribute = 'destination';

    /** Active sell-deck destinations for a customer and route type: prefix => "Destination (prefix) · rate". */
    public static function destinationOptions(?string $carrierId, ?string $type, ?string $date): array
    {
        if (! $carrierId || ! $type) {
            return [];
        }
        $date = $date ?: today()->toDateString();

        return Rate::where('carrier_id', $carrierId)->where('direction', 'sell')->where('route_type', $type)
            ->where('effective_from', '<=', $date)->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>', $date))
            ->whereHas('deck', fn ($q) => $q->whereIn('status', ['active', 'superseded']))->orderBy('destination')->get()
            ->mapWithKeys(fn ($r) => [$r->prefix => $r->destination.' ('.$r->prefix.') · '.$r->currency.' '.rtrim(rtrim(number_format((float) $r->rate, 6), '0'), '.')])->all();
    }

    public static function form(Schema $schema): Schema
    {
        $margins = fn () => Access::can(auth()->user(), 'telecom.margins');
        $going = fn (Get $get) => ($r = TelecomUsage::goingRate((string) $get('customer_carrier_id'), (string) $get('route_type'), $get('prefix'), (string) ($get('date') ?: today()->toDateString()))) ? (float) $r->rate : null;

        return $schema->columns(1)->components([
            Section::make('Who and what')->columns(3)->schema([
                DatePicker::make('date')->required()->default(today())->maxDate(today())->live(),
                Select::make('customer_carrier_id')->label('Customer')->required()->searchable()->live()
                    ->options(fn () => Carrier::whereIn('role', ['customer', 'both'])->whereIn('status', ['active', 'testing'])->orderBy('name')->pluck('name', 'id'))
                    ->afterStateUpdated(fn (Set $set) => $set('prefix', null)),
                Select::make('route_type')->label('Route type')->required()->default('cli')->live()
                    ->options(TelecomUsage::TYPES)->afterStateUpdated(fn (Set $set) => $set('prefix', null)),
                Select::make('prefix')->label('Pick from their rate deck')->searchable()->live()->columnSpan(2)
                    ->helperText('From the customer\'s active sell deck for this route type. Not listed? Build or approve their sell deck first.')
                    ->options(fn (Get $get) => static::destinationOptions($get('customer_carrier_id'), $get('route_type'), $get('date')))
                    ->getOptionLabelUsing(fn ($value, Get $get) => static::destinationOptions($get('customer_carrier_id'), $get('route_type'), $get('date'))[$value] ?? $value)
                    ->afterStateUpdated(function ($state, Get $get, Set $set) {
                        $r = $state ? TelecomUsage::goingRate((string) $get('customer_carrier_id'), (string) $get('route_type'), $state, (string) ($get('date') ?: today()->toDateString())) : null;
                        $set('destination', $r?->destination ?? $get('destination'));
                        $set('sell_rate', $r ? (float) $r->rate : null);
                    }),
                TextInput::make('destination')->label('Destination name')->required()->maxLength(120)->helperText('Filled in when you pick from the rate deck.'),
            ]),
            Section::make('Usage and rate')->columns(3)->schema([
                TextInput::make('minutes')->label('Duration or units')->required()->live(onBlur: true)
                    ->placeholder('3022:56')
                    ->regex('/^\s*(\d[\d,]*(\.\d+)?|\d+:[0-5]?\d(:[0-5]?\d)?)\s*$/')
                    ->validationMessages(['regex' => 'Type the duration exactly as the switch shows it (e.g. 3022:56), or decimal minutes, or a number of SMS.'])
                    ->formatStateUsing(fn ($state) => $state === null ? null : rtrim(rtrim(number_format((float) $state, 4, '.', ''), '0'), '.'))
                    ->helperText(function ($state) {
                        try {
                            $m = TelecomUsage::parseDuration($state);
                        } catch (\InvalidArgumentException) {
                            return 'Type it as the switch shows it, e.g. 3022:56';
                        }

                        return $m === null ? 'Copy the DUR column from the switch as is, e.g. 3022:56 (minutes:seconds). SMS: the count.' : 'Billed as '.TelecomUsage::clock($m).' = '.number_format($m, 4).' min';
                    }),
                TextInput::make('sell_rate')->label('Rate charged')->numeric()->minValue(0)->live(onBlur: true)
                    ->helperText(fn (Get $get) => ($g = $going($get)) !== null ? 'Going rate: '.rtrim(rtrim(number_format($g, 6), '0'), '.').' — leave as is unless agreed otherwise.' : 'No going rate found for this destination.'),
                TextInput::make('rate_note')->label('Why a different rate?')
                    ->visible(fn (Get $get) => ($g = $going($get)) !== null && filled($get('sell_rate')) && abs((float) $get('sell_rate') - $g) >= 0.000001)
                    ->required(fn (Get $get) => ($g = $going($get)) !== null && filled($get('sell_rate')) && abs((float) $get('sell_rate') - $g) >= 0.000001)
                    ->placeholder('e.g. promo agreed with customer by email on 20 Nov'),
                TextInput::make('attempts')->numeric()->minValue(0),
                TextInput::make('connected')->numeric()->minValue(0),
                Select::make('vendor_carrier_id')->label('Vendor (carried by)')->visible($margins)->searchable()
                    ->options(fn () => Carrier::whereIn('role', ['vendor', 'both'])->orderBy('name')->pluck('name', 'id')),
                TextInput::make('buy_rate')->label('Buy rate')->visible($margins)->numeric()->helperText('Leave empty to use the best active vendor rate.'),
                Hidden::make('entered_by_id')->default(fn () => auth()->id()),
                Hidden::make('source')->default('manual'),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        $margins = fn () => Access::can(auth()->user(), 'telecom.margins');

        return $table
            ->defaultSort('date', 'desc')
            ->columns([
                TextColumn::make('date')->date('D j M')->sortable(),
                TextColumn::make('customerCarrier.name')->label('Customer')->searchable()->sortable(),
                TextColumn::make('route_type')->label('Type')->badge()->formatStateUsing(fn ($state) => TelecomUsage::TYPES[$state] ?? strtoupper($state))
                    ->color(fn ($state) => match ($state) { 'tdm' => 'info', 'cc' => 'warning', 'sms' => 'gray', default => 'success' }),
                TextColumn::make('destination')->searchable()->description(fn ($record) => $record->prefix),
                TextColumn::make('minutes')->label('Units')->numeric(2)->sortable()->description(fn ($record) => $record->route_type === 'sms' ? null : $record->clock())->summarize(\Filament\Tables\Columns\Summarizers\Sum::make()->label('Total')),
                TextColumn::make('sell_rate')->label('Rate')->numeric(6),
                IconColumn::make('rate_check')->label('Going rate?')
                    ->state(fn ($record) => TelecomUsage::check($record->sell_rate !== null ? (float) $record->sell_rate : null, $record->deck_rate !== null ? (float) $record->deck_rate : null))
                    ->icon(fn ($state) => $state === 'ok' ? 'heroicon-o-check-circle' : 'heroicon-o-exclamation-triangle')
                    ->color(fn ($state) => $state === 'ok' ? 'success' : 'warning')
                    ->tooltip(fn ($record, $state) => match ($state) {
                        'ok' => 'Matches the going rate',
                        'above', 'below' => ucfirst($state).' the going rate ('.rtrim(rtrim(number_format((float) $record->deck_rate, 6), '0'), '.').')'.($record->rate_note ? ': '.$record->rate_note : ''),
                        'no_deck' => 'No active sell deck rate for this destination',
                        default => 'No rate charged',
                    }),
                TextColumn::make('revenue')->money(fn ($record) => $record->currency)->sortable(),
                TextColumn::make('cost')->visible($margins)->money(fn ($record) => $record->currency)->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('vendorCarrier.name')->label('Vendor')->visible($margins)->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('invoice.number')->label('Invoice')->placeholder('Not invoiced')->badge()->color('gray'),
                TextColumn::make('source')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('enteredBy.name')->label('Entered by')->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Filter::make('period')->schema([DatePicker::make('from'), DatePicker::make('until')])
                    ->query(fn (Builder $query, array $data) => $query->when($data['from'] ?? null, fn ($q, $v) => $q->whereDate('date', '>=', $v))->when($data['until'] ?? null, fn ($q, $v) => $q->whereDate('date', '<=', $v))),
                SelectFilter::make('customer_carrier_id')->label('Customer')->relationship('customerCarrier', 'name')->searchable(),
                SelectFilter::make('route_type')->label('Route type')->options(TelecomUsage::TYPES),
                TernaryFilter::make('invoiced')->nullable()->attribute('invoice_id')->trueLabel('Invoiced')->falseLabel('Not invoiced yet'),
            ])
            ->recordActions([
                EditAction::make()->visible(fn ($record) => ! $record->invoice_id),
                DeleteAction::make()->visible(fn ($record) => ! $record->invoice_id),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()->action(fn ($records) => $records->whereNull('invoice_id')->each->delete()),
                ]),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageTrafficEntries::route('/'),
        ];
    }
}
