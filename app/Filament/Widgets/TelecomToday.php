<?php

namespace App\Filament\Widgets;

use App\Authz\Access;
use App\Services\TelecomUsage;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/** Dashboard strip for the telecom desk: today's units per route type, rate flags and what is waiting to be invoiced. */
class TelecomToday extends StatsOverviewWidget
{
    protected static ?int $sort = 1;

    protected ?string $heading = 'Telecom today';

    public static function canView(): bool
    {
        return Access::can(auth()->user(), 'telecom.traffic');
    }

    protected function getStats(): array
    {
        $usage = app(TelecomUsage::class);
        $today = today()->toDateString();
        $day = $usage->day($today);
        $url = '/app/daily-usage';
        $stats = [];

        foreach (['tdm', 'cli', 'cc'] as $type) {
            $t = $day['totals']->where('type', $type);
            $stats[] = Stat::make(TelecomUsage::TYPES[$type].' today', number_format($t->sum('minutes'), 2).' min')
                ->description($t->isEmpty() ? 'Nothing logged yet' : $t->map(fn ($x) => $x['currency'].' '.number_format($x['revenue'], 2))->implode(' · '))
                ->icon('heroicon-o-phone-arrow-up-right')->color($t->isEmpty() ? 'gray' : 'success')->url($url);
        }

        $waiting = $usage->uninvoiced($today);
        $stats[] = Stat::make('Waiting to be invoiced', $waiting->isEmpty() ? 'Nothing' : $waiting->groupBy('currency')->map(fn ($g, $c) => $c.' '.number_format($g->sum('amount'), 2))->implode(' · '))
            ->description($waiting->count().' customer(s)'.($day['flags'] ? ' · '.$day['flags'].' rate flag(s) today' : ''))
            ->icon('heroicon-o-document-currency-dollar')->color($day['flags'] ? 'warning' : ($waiting->isEmpty() ? 'gray' : 'info'))->url($url);

        return $stats;
    }
}
