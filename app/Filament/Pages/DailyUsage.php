<?php

namespace App\Filament\Pages;

use App\Authz\Access;
use App\Filament\Resources\TrafficEntries\TrafficEntryResource;
use App\Services\TelecomUsage;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;

/** Telecom → Daily usage: who used what (TDM / CLI / CC / SMS) at what rate, uninvoiced totals and "Generate invoices". */
class DailyUsage extends Page
{
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-presentation-chart-line';

    protected static string|\UnitEnum|null $navigationGroup = 'Telecom';

    protected static ?int $navigationSort = 2;

    protected static ?string $navigationLabel = 'Daily usage';

    protected static ?string $title = 'Daily usage';

    protected static ?string $slug = 'daily-usage';

    protected string $view = 'filament.pages.daily-usage';

    public string $date = '';

    public static function canAccess(): bool
    {
        return Access::can(auth()->user(), 'telecom.traffic');
    }

    public function mount(): void
    {
        $this->date = request()->query('date', today()->toDateString());
    }

    public function getSubheading(): ?string
    {
        return 'Units used by each customer per route type, the rate charged and whether it was the going rate. Invoice uninvoiced usage from here.';
    }

    public function shiftDay(int $days): void
    {
        $this->date = CarbonImmutable::parse($this->date)->addDays($days)->min(today())->toDateString();
    }

    protected function getHeaderActions(): array
    {
        $u = auth()->user();
        $usage = app(TelecomUsage::class);

        return [
            Action::make('log')->label('Log usage')->icon('heroicon-o-plus')->url(TrafficEntryResource::getUrl('index'))
                ->visible(Access::can($u, 'telecom.traffic', 'create')),

            Action::make('report')->label('Add to my daily report')->icon('heroicon-o-document-text')->color('gray')
                ->requiresConfirmation()->modalDescription(fn () => $usage->summaryText($this->date))
                ->action(function () use ($usage, $u) {
                    $usage->postToDailyReport($u, $this->date);
                    Notification::make()->title('Usage summary added to your daily report')->success()->send();
                }),

            Action::make('invoice')->label('Generate invoices')->icon('heroicon-o-document-currency-dollar')->color('success')
                ->visible(Access::can($u, 'telecom.billing', 'create') && Access::can($u, 'finance.invoices', 'create'))
                ->modalHeading('Generate invoices from usage')->modalSubmitActionLabel('Generate invoices')
                ->modalDescription('One invoice per customer for usage not yet invoiced in the date range you choose (for example a 7/3 cycle: Monday to Sunday, due 3 days later). Invoices are created as drafts for you to check and send, and Finance is alerted.')
                ->schema([
                    DatePicker::make('from')->label('Usage from (leave empty for all earlier usage)')->maxDate(today())->live(),
                    DatePicker::make('up_to')->label('Usage up to and including')->required()->default(fn () => $this->date)->maxDate(today())->afterOrEqual('from')->live(),
                    CheckboxList::make('carriers')->label('Customers')->required()->bulkToggleable()
                        ->options(fn ($get) => $usage->uninvoiced($get('up_to') ?: $this->date, $get('from') ?: null)->mapWithKeys(fn ($r) => [$r['carrier_id'] => $r['customer'].' — '.$r['currency'].' '.number_format($r['amount'], 2).' · '.number_format($r['minutes'], 2).' units ('.CarbonImmutable::parse($r['from'])->format('j M').' – '.CarbonImmutable::parse($r['to'])->format('j M').')'])->all())
                        ->default(fn () => $usage->uninvoiced($this->date)->pluck('carrier_id')->unique()->values()->all()),
                    DatePicker::make('due_date')->label('Payment due on')->required()->minDate(today())->default(fn () => today()->addDays(7)),
                ])
                ->action(function (array $data) use ($usage, $u) {
                    $days = (int) today()->diffInDays(CarbonImmutable::parse($data['due_date']));
                    $made = $usage->generateInvoices($data['carriers'], $data['up_to'], $u, $days, $data['from'] ?? null);
                    $made->isEmpty()
                        ? Notification::make()->title('Nothing to invoice for those customers')->warning()->send()
                        : Notification::make()->title($made->count().' invoice(s) created as drafts')->body('Finance has been alerted. Open Invoices to check and send them.')->success()
                            ->actions([Action::make('open')->label('Open invoices')->url('/app/invoices')])->send();
                }),
        ];
    }

    protected function getViewData(): array
    {
        $usage = app(TelecomUsage::class);
        $day = $usage->day($this->date);

        return [
            'day' => $day,
            'uninvoiced' => $usage->uninvoiced($this->date),
            'types' => TelecomUsage::TYPES,
            'showCost' => Access::can(auth()->user(), 'telecom.margins'),
            'isToday' => $this->date === today()->toDateString(),
            'label' => CarbonImmutable::parse($this->date)->format('l, j F Y'),
        ];
    }
}
