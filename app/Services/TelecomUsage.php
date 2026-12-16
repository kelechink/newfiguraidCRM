<?php

namespace App\Services;

use App\Domain\Telecom;
use App\Models\BusinessUnit;
use App\Models\Carrier;
use App\Models\DailyReport;
use App\Models\Invoice;
use App\Models\Rate;
use App\Models\TrafficEntry;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Daily telecom usage: what each customer used per route type (TDM / CLI / CC / SMS), at what rate,
 * whether that was the going rate (their active sell deck), and turning uninvoiced usage into invoices.
 */
class TelecomUsage
{
    public const TYPES = ['tdm' => 'TDM', 'cli' => 'CLI', 'cc' => 'CC', 'sms' => 'SMS'];

    /** Rates differing by less than this (per minute) count as the going rate. */
    private const TOLERANCE = 0.000001;

    /** The customer's going sell rate for a number/prefix on a date (longest matching prefix in an active sell deck). */
    public static function goingRate(string $carrierId, string $routeType, ?string $prefix, string $date): ?Rate
    {
        if (! $prefix) {
            return null;
        }
        $rates = Rate::where('carrier_id', $carrierId)->where('direction', 'sell')->where('route_type', $routeType)
            ->where('effective_from', '<=', $date)->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>', $date))
            ->whereHas('deck', fn ($q) => $q->whereIn('status', ['active', 'superseded']))
            ->orderByDesc('effective_from')->get();

        return Telecom::matchPrefix($prefix, $rates);
    }

    /**
     * Turn what was typed into minutes. Accepts decimal minutes (3022.93) or a switch duration:
     * "3022:56" is 3,022 min 56 s and "50:22:56" is 50 h 22 min 56 s. Kept to the second (4 decimals).
     */
    public static function parseDuration(mixed $value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }
        $v = str_replace([',', ' '], '', trim((string) $value));
        if (preg_match('/^(\d+):([0-5]?\d)(?::([0-5]?\d))?$/', $v, $m)) {
            [$a, $b, $c] = [(int) $m[1], (int) $m[2], isset($m[3]) ? (int) $m[3] : null];

            return round($c === null ? $a + $b / 60 : $a * 60 + $b + $c / 60, 4);
        }
        if (! is_numeric($v)) {
            throw new \InvalidArgumentException("Units must be a number or a duration like 3022:56, not \"{$value}\".");
        }

        return round((float) $v, 4);
    }

    /** Nigerian customers are charged VAT on telecom services. */
    public static function isNigerian(?Carrier $c): bool
    {
        return in_array(strtolower(trim((string) $c?->country)), ['nigeria', 'ng', 'nga'], true);
    }

    /** Minutes shown the way the switch shows them: 20197.2667 → "20,197:16". */
    public static function clock(float $minutes): string
    {
        $seconds = (int) round($minutes * 60);

        return number_format(intdiv($seconds, 60)).':'.str_pad((string) ($seconds % 60), 2, '0', STR_PAD_LEFT);
    }

    /** Fill in the going rate, default the charged rate to it, and work out revenue and cost. Runs on every save. */
    public static function price(TrafficEntry $e): void
    {
        if ($e->exists && $e->getOriginal('invoice_id') && $e->isDirty(['minutes', 'sell_rate', 'customer_carrier_id', 'date', 'route_type', 'prefix'])) {
            throw new RuntimeException('This usage is already invoiced. Raise a credit note or dispute instead of editing it.');
        }
        $date = CarbonImmutable::parse($e->date)->toDateString();
        $going = self::goingRate($e->customer_carrier_id, $e->route_type ?: 'cli', $e->prefix, $date);
        $e->deck_rate = $going?->rate;
        if ($e->sell_rate === null && $going) {
            $e->sell_rate = $going->rate;
        }
        if ($e->currency === null || $e->currency === '') {
            $e->currency = Carrier::find($e->customer_carrier_id)?->currency ?? 'USD';
        }
        if ($e->buy_rate === null && $e->prefix) {
            $best = RateDeckService::bestBuy([$e->prefix], $e->currency, $e->route_type ?: 'cli');
            $e->buy_rate = isset($best[$e->prefix]) ? round($best[$e->prefix], 6) : null;
        }
        $e->revenue = round((float) $e->minutes * (float) $e->sell_rate, 4);
        $e->cost = round((float) $e->minutes * (float) $e->buy_rate, 4);
    }

    /** ok | above | below | no_deck | no_rate */
    public static function check(?float $charged, ?float $going): string
    {
        return match (true) {
            $charged === null => 'no_rate',
            $going === null => 'no_deck',
            abs($charged - $going) < self::TOLERANCE => 'ok',
            $charged > $going => 'above',
            default => 'below',
        };
    }

    /** One day's usage: rows per customer + route type + destination + rate, and totals per route type (per currency). */
    public function day(string $date): array
    {
        $rows = TrafficEntry::with('customerCarrier:id,name')->whereDate('date', $date)->get()
            ->groupBy(fn ($e) => implode('|', [$e->customer_carrier_id, $e->route_type, $e->destination, (string) $e->sell_rate, $e->currency]))
            ->map(function (Collection $g) {
                $f = $g->first();
                $rate = $f->sell_rate !== null ? (float) $f->sell_rate : null;
                $deck = $f->deck_rate !== null ? (float) $f->deck_rate : null;

                return [
                    'customer' => $f->customerCarrier?->name ?? '—', 'customer_id' => $f->customer_carrier_id, 'type' => $f->route_type,
                    'destination' => $f->destination, 'prefix' => $f->prefix, 'minutes' => round((float) $g->sum('minutes'), 2),
                    'rate' => $rate, 'going' => $deck, 'check' => self::check($rate, $deck), 'currency' => $f->currency,
                    'revenue' => round((float) $g->sum('revenue'), 2), 'cost' => round((float) $g->sum('cost'), 2),
                    'note' => $g->pluck('rate_note')->filter()->unique()->implode('; '), 'invoiced' => $g->every(fn ($e) => $e->invoice_id),
                ];
            })->sortBy(['customer', 'type', 'destination'])->values();

        $totals = $rows->groupBy(fn ($r) => $r['type'].'|'.$r['currency'])->map(fn ($g) => [
            'type' => $g->first()['type'], 'currency' => $g->first()['currency'], 'minutes' => round($g->sum('minutes'), 2),
            'revenue' => round($g->sum('revenue'), 2), 'cost' => round($g->sum('cost'), 2), 'customers' => $g->pluck('customer_id')->unique()->count(),
        ])->sortBy('type')->values();

        return ['rows' => $rows, 'totals' => $totals, 'flags' => $rows->whereIn('check', ['above', 'below', 'no_deck', 'no_rate'])->count()];
    }

    /** Uninvoiced usage per customer up to and including a date, optionally from a start date. */
    public function uninvoiced(string $upTo, ?string $from = null): Collection
    {
        return TrafficEntry::query()->whereNull('invoice_id')->whereDate('date', '<=', $upTo)->when($from, fn ($q) => $q->whereDate('date', '>=', $from))->where('revenue', '>', 0)
            ->selectRaw('customer_carrier_id, currency, min(date) first_day, max(date) last_day, sum(minutes) minutes, sum(revenue) revenue, count(*) lines_count')
            ->groupBy('customer_carrier_id', 'currency')->get()
            ->map(function ($r) {
                $c = Carrier::find($r->customer_carrier_id);

                return ['carrier_id' => $r->customer_carrier_id, 'customer' => $c?->name ?? '—', 'mode' => $c?->billing_mode ?? 'postpaid', 'currency' => $r->currency,
                    'from' => CarbonImmutable::parse($r->first_day)->toDateString(), 'to' => CarbonImmutable::parse($r->last_day)->toDateString(),
                    'minutes' => round((float) $r->minutes, 2), 'amount' => round((float) $r->revenue, 2)];
            })->sortBy('customer')->values();
    }

    /**
     * Turn uninvoiced usage up to a date into one invoice per customer (and currency), mark that usage as billed,
     * and alert Finance. Invoices are created as drafts so Telecom can review and send them.
     *
     * @return Collection<int, Invoice>
     */
    public function generateInvoices(array $carrierIds, string $upTo, ?User $by, int $dueInDays = 7, ?string $from = null): Collection
    {
        $unit = BusinessUnit::where('code', 'TELECOM')->firstOrFail();
        $made = collect();
        $who = $by?->name ?? 'Figuraid OS (automatic billing)';

        foreach (Carrier::whereIn('id', $carrierIds)->get() as $c) {
            $made = $made->merge(DB::transaction(function () use ($c, $upTo, $from, $who, $unit, $dueInDays) {
                $entries = TrafficEntry::where('customer_carrier_id', $c->id)->whereNull('invoice_id')->whereDate('date', '<=', $upTo)->when($from, fn ($q) => $q->whereDate('date', '>=', $from))->where('revenue', '>', 0)->lockForUpdate()->get();
                $out = [];
                foreach ($entries->groupBy('currency') as $currency => $list) {
                    $first = CarbonImmutable::parse($list->min('date'));
                    $last = CarbonImmutable::parse($list->max('date'));
                    $issue = CarbonImmutable::today();
                    // Settle in naira: convert at the day's rate (parallel by default) and charge VAT on the naira amount.
                    $settle = $c->settle_currency && $c->settle_currency !== $currency ? $c->settle_currency : null;
                    $rate = $settle ? self::settlementRate($currency, $issue->toDateString()) : null;
                    $invCurrency = $settle && $rate ? $settle : $currency;
                    $inv = Invoice::forceCreate([
                        'unit_id' => $unit->id, 'carrier_id' => $c->id, 'contact_id' => $c->contact_id, 'currency' => $invCurrency,
                        'fx_rate' => FxService::rate($invCurrency, $issue->toDateString()) ?? 1, 'fx_rate_official' => FxService::rateFor($invCurrency, 'official', $issue->toDateString()),
                        'source_currency' => $invCurrency !== $currency ? $currency : null, 'source_rate' => $invCurrency !== $currency ? $rate : null,
                        'issue_date' => $issue, 'due_date' => $issue->addDays($dueInDays), 'status' => 'draft', 'kind' => 'invoice',
                    ]);
                    self::priceLines($inv, $list, $c);
                    $inv->forceFill(['notes' => self::usageNotes($inv, $list, $first, $last, $who, $c)])->save();
                    if ($c->billing_mode === 'prepaid') {
                        $inv->forceFill(['amount_paid' => $inv->total, 'status' => 'paid'])->save();
                    }
                    TrafficEntry::whereIn('id', $list->pluck('id'))->update(['invoice_id' => $inv->id]);
                    $out[] = $inv->refresh();
                }

                return $out;
            }));
        }

        if ($made->isNotEmpty()) {
            $sum = $made->groupBy('currency')->map(fn ($g, $cur) => $cur.' '.number_format((float) $g->sum('total'), 2))->implode(', ');
            Ops::notifyRoles(['finance', 'admin', 'super_admin'], 'Telecom invoices generated', $who.' generated '.$made->count().' invoice(s) for usage '.($from ? 'from '.CarbonImmutable::parse($from)->format('j M').' ' : '').'up to '.CarbonImmutable::parse($upTo)->format('j M Y').': '.$sum.'.', '/app/invoices', true);
        }

        return $made;
    }

    /** ₦ per unit used to settle a foreign-currency deck in naira: the day's parallel rate, else the usual rate. */
    public static function settlementRate(string $currency, string $date): ?float
    {
        return FxService::rateFor($currency, 'parallel', $date) ?? FxService::rate($currency, $date);
    }

    /**
     * (Re)build an invoice's lines from its usage: one line per route type, destination and rate, with the switch
     * duration (min:sec). Converted invoices price each minute at deck rate × source_rate. VAT: 7.5% for Nigerian
     * customers and anything billed in naira; foreign carriers are treated as an export of services (confirm with your tax adviser).
     */
    public static function priceLines(Invoice $inv, Collection $list, Carrier $c): void
    {
        $inv->lines()->delete();
        $first = CarbonImmutable::parse($list->min('date'));
        $last = CarbonImmutable::parse($list->max('date'));
        $rate = $inv->source_currency ? (float) $inv->source_rate : null;
        $groups = $list->groupBy(fn ($e) => implode('|', [$e->route_type, $e->destination, (string) $e->sell_rate]))->sortKeys();
        foreach ($groups as $g) {
            $f = $g->first();
            $exact = (float) $g->sum('minutes');
            $qty = round($exact, 2);
            $deck = rtrim(rtrim(number_format((float) $f->sell_rate, 6), '0'), '.');
            $price = $rate ? round((float) $f->sell_rate * $rate, 4) : (float) $f->sell_rate;
            $units = $f->route_type === 'sms' ? number_format($qty, 0).' SMS' : self::clock($exact).' ('.number_format($exact, 2).' min)';
            $at = $rate ? $inv->currency.' '.rtrim(rtrim(number_format($price, 4), '0'), '.').' ('.$inv->source_currency.' '.$deck.' at '.number_format($rate, 2).')' : $deck;
            $inv->lines()->create(['description' => (self::TYPES[$f->route_type] ?? strtoupper($f->route_type)).' · '.$f->destination.' · '.$first->format('j').'–'.$last->format('j M Y').' — '.$units.' @ '.$at,
                'quantity' => $qty, 'unit_price' => $price, 'vatable' => $inv->currency === 'NGN' || self::isNigerian($c), 'amount' => $rate ? round($qty * $price, 2) : round((float) $g->sum('revenue'), 2)]);
        }
        InvoiceService::recalc($inv);
    }

    public static function usageNotes(Invoice $inv, Collection $list, CarbonImmutable $first, CarbonImmutable $last, string $who, Carrier $c): string
    {
        $minutes = (float) $list->sum('minutes');
        $deckTotal = round((float) $list->sum('revenue'), 2);
        $lines = ['Usage '.$first->format('j M').' – '.$last->format('j M Y').' · '.self::clock($minutes).' ('.number_format($minutes, 2).' min)'.($c->billing_cycle ? ' · '.$c->billing_cycle.' billing cycle' : '')];
        if ($inv->source_currency) {
            $lines[] = 'Priced at '.$inv->source_currency.' '.number_format($deckTotal, 2).', converted at '.$inv->currency.' '.number_format((float) $inv->source_rate, 2).' per '.$inv->source_currency.' (rate of '.$inv->issue_date->format('j M Y').'); VAT on the naira amount.';
        }
        $lines[] = 'Payment by bank transfer by '.$inv->due_date->format('j M Y').'. All bank and intermediary charges are borne by the payer.';
        $lines[] = 'Generated by '.$who.($c->billing_mode === 'prepaid' ? ' · settled from prepaid balance' : '');

        return implode(PHP_EOL, $lines);
    }

    /** Plain-text summary for the daily report and the evening alert. */
    public function summaryText(string $date): string
    {
        $d = $this->day($date);
        if ($d['rows']->isEmpty()) {
            return 'Telecom usage '.CarbonImmutable::parse($date)->format('D j M Y').': no usage recorded.';
        }
        $lines = ['Telecom usage '.CarbonImmutable::parse($date)->format('D j M Y').':'];
        foreach ($d['totals'] as $t) {
            $lines[] = '• '.self::TYPES[$t['type']].': '.number_format($t['minutes'], 2).' min · '.$t['currency'].' '.number_format($t['revenue'], 2).' · '.$t['customers'].' customer(s)';
        }
        foreach ($d['rows']->groupBy('customer') as $customer => $g) {
            $parts = $g->groupBy('type')->map(fn ($x, $type) => self::TYPES[$type].' '.number_format($x->sum('minutes'), 2).' min')->implode(', ');
            $lines[] = '– '.$customer.': '.$parts.' · '.$g->first()['currency'].' '.number_format($g->sum('revenue'), 2);
        }
        if ($d['flags']) {
            $lines[] = '⚠ '.$d['flags'].' line(s) not at the going rate or without a rate — see Telecom → Daily usage.';
        }

        return implode("\n", $lines);
    }

    /** Add the day's usage summary to the user's end-of-day report (creates it if needed, replaces an earlier summary). */
    public function postToDailyReport(User $u, string $date): DailyReport
    {
        $text = $this->summaryText($date);
        $r = DailyReport::firstOrNew(['user_id' => $u->id, 'date' => $date]);
        $done = preg_replace('/\n*Telecom usage .*?(?=\n\n|\z)/s', '', (string) $r->done);
        $r->done = trim(trim((string) $done)."\n\n".$text);
        $r->save();

        return $r;
    }
}
