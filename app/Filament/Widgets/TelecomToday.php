<?php

namespace App\Filament\Widgets;

use App\Authz\Access;
use App\Models\TrafficEntry;
use App\Services\TelecomUsage;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/**
 * Dashboard strip for the telecom desk: this month's units per route type, rate flags on the last day logged and what is
 * waiting to be invoiced. Usage is logged the morning after, so "today" would always read zero.
 */
class TelecomToday extends StatsOverviewWidget
{
    protected static ?int $sort = 1;

    protected ?string $heading = 'Telecom this month';

    public static function canView(): bool
    {
        return Access::can(auth()->user(), 'telecom.traffic');
    }

    protected function getStats(): array
    {
        $usage = app(TelecomUsage::class);
        $today = today()->toDateString();
        $from = today()->startOfMonth()->toDateString();
        $month = TrafficEntry::query()->whereDate('date', '>=', $from)->whereDate('date', '<=', $today)
            ->selectRaw('route_type, currency, sum(minutes) minutes, sum(revenue) revenue, count(distinct date) days')
            ->groupBy('route_type', 'currency')->get();
        $lastDay = TrafficEntry::query()->whereDate('date', '>=', $from)->whereDate('date', '<=', $today)->max('date');
        $lastDay = $lastDay ? \Illuminate\Support\Carbon::parse($lastDay) : null;
        $flags = $lastDay ? $usage->day($lastDay->toDateString())['flags'] : 0;
        $url = '/app/daily-usage';
        $stats = [];

        foreach (['tdm', 'cli', 'cc'] as $type) {
            $t = $month->where('route_type', $type);
            $days = (int) $t->max('days');
            $stats[] = Stat::make(TelecomUsage::TYPES[$type].' this month', number_format((float) $t->sum('minutes'), 2).' min')
                ->description($t->isEmpty() ? 'Nothing logged yet this month'
                    : $t->map(fn ($x) => $x->currency.' '.number_format((float) $x->revenue, 2))->implode(' · ').' · '.$days.' '.str('day')->plural($days))
                ->icon('heroicon-o-phone-arrow-up-right')->color($t->isEmpty() ? 'gray' : 'success')->url($url);
        }

        $waiting = $usage->uninvoiced($today);
        $stats[] = Stat::make('Waiting to be invoiced', $waiting->isEmpty() ? 'Nothing' : $waiting->groupBy('currency')->map(fn ($g, $c) => $c.' '.number_format($g->sum('amount'), 2))->implode(' · '))
            ->description($waiting->count().' customer(s)'.($flags ? ' · '.$flags.' rate flag(s) on '.$lastDay->format('j M') : ''))
            ->icon('heroicon-o-document-currency-dollar')->color($flags ? 'warning' : ($waiting->isEmpty() ? 'gray' : 'info'))->url($url);

        return $stats;
    }
}
