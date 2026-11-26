<x-filament-panels::page>
    @php
        $fmtRate = fn ($r) => $r === null ? '—' : rtrim(rtrim(number_format((float) $r, 6), '0'), '.');
        $checks = [
            'ok' => ['Going rate', 'fos-chip-ok'],
            'above' => ['Above going rate', 'fos-chip-warn'],
            'below' => ['Below going rate', 'fos-chip-bad'],
            'no_deck' => ['No sell deck', 'fos-chip-warn'],
            'no_rate' => ['No rate', 'fos-chip-bad'],
        ];
    @endphp

    <div class="fos-usage-bar">
        <x-filament::button color="gray" size="sm" icon="heroicon-m-chevron-left" wire:click="shiftDay(-1)">Previous day</x-filament::button>
        <div class="fos-usage-date">
            <input type="date" wire:model.live="date" max="{{ today()->toDateString() }}" class="fos-date-input">
            <span>{{ $label }}{{ $isToday ? ' · today so far' : '' }}</span>
        </div>
        <x-filament::button color="gray" size="sm" icon="heroicon-m-chevron-right" icon-position="after" wire:click="shiftDay(1)" :disabled="$isToday">Next day</x-filament::button>
    </div>

    {{-- Totals per route type --}}
    <div class="fos-usage-cards">
        @forelse ($day['totals'] as $t)
            <div class="fos-usage-card fos-type-{{ $t['type'] }}">
                <div class="fos-usage-card-type">{{ $types[$t['type']] ?? strtoupper($t['type']) }}</div>
                <div class="fos-usage-card-value">{{ number_format($t['minutes'], 2) }} <small>{{ $t['type'] === 'sms' ? 'SMS' : 'min' }}</small></div>
                <div class="fos-usage-card-sub">{{ $t['currency'] }} {{ number_format($t['revenue'], 2) }} · {{ $t['customers'] }} customer{{ $t['customers'] === 1 ? '' : 's' }}
                    @if ($showCost && $t['revenue'] > 0) · margin {{ number_format(($t['revenue'] - $t['cost']) / $t['revenue'] * 100, 1) }}% @endif
                </div>
            </div>
        @empty
            <div class="fos-usage-card fos-usage-empty">No usage recorded for this day yet. Use <strong>Log usage</strong> or import a CDR file.</div>
        @endforelse
        @if ($day['flags'])
            <div class="fos-usage-card fos-usage-flag">
                <div class="fos-usage-card-type">Needs a look</div>
                <div class="fos-usage-card-value">{{ $day['flags'] }}</div>
                <div class="fos-usage-card-sub">line(s) not at the going rate or without a rate</div>
            </div>
        @endif
    </div>

    <x-filament::section heading="Usage by customer" description="Each line is one customer, route type, destination and rate for the day.">
        @if ($day['rows']->isEmpty())
            <p class="fos-muted">Nothing to show.</p>
        @else
            <div class="fos-table-wrap">
                <table class="fos-table">
                    <thead><tr>
                        <th>Customer</th><th>Type</th><th>Destination</th><th class="r">Units</th><th class="r">Rate charged</th><th class="r">Going rate</th><th>Check</th><th class="r">Amount</th>
                        @if ($showCost)<th class="r">Margin</th>@endif
                        <th>Invoiced</th>
                    </tr></thead>
                    <tbody>
                    @foreach ($day['rows']->groupBy('customer') as $customer => $rows)
                        @foreach ($rows as $i => $r)
                            <tr>
                                <td>@if ($loop->first)<strong>{{ $customer }}</strong>@endif</td>
                                <td><span class="fos-type fos-type-{{ $r['type'] }}">{{ $types[$r['type']] ?? strtoupper($r['type']) }}</span></td>
                                <td>{{ $r['destination'] }} <span class="fos-muted">{{ $r['prefix'] }}</span></td>
                                <td class="r">{{ number_format($r['minutes'], 2) }}</td>
                                <td class="r">{{ $fmtRate($r['rate']) }}</td>
                                <td class="r">{{ $fmtRate($r['going']) }}</td>
                                <td><span class="fos-chip {{ $checks[$r['check']][1] }}" @if ($r['note']) title="{{ $r['note'] }}" @endif>{{ $checks[$r['check']][0] }}</span>
                                    @if ($r['note'])<div class="fos-muted fos-note">{{ $r['note'] }}</div>@endif</td>
                                <td class="r">{{ $r['currency'] }} {{ number_format($r['revenue'], 2) }}</td>
                                @if ($showCost)<td class="r">{{ $r['revenue'] > 0 ? number_format(($r['revenue'] - $r['cost']) / $r['revenue'] * 100, 1).'%' : '—' }}</td>@endif
                                <td>{{ $r['invoiced'] ? 'Yes' : '—' }}</td>
                            </tr>
                        @endforeach
                        <tr class="fos-subtotal">
                            <td colspan="3">{{ $customer }} total</td>
                            <td class="r">{{ number_format($rows->sum('minutes'), 2) }}</td><td colspan="3"></td>
                            <td class="r">{{ $rows->first()['currency'] }} {{ number_format($rows->sum('revenue'), 2) }}</td>
                            @if ($showCost)<td></td>@endif<td></td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-filament::section>

    <x-filament::section heading="Waiting to be invoiced" description="All usage up to this day that has not been invoiced yet. Use Generate invoices (top right) to bill it.">
        @if ($uninvoiced->isEmpty())
            <p class="fos-muted">Everything up to this day has been invoiced.</p>
        @else
            <div class="fos-table-wrap">
                <table class="fos-table">
                    <thead><tr><th>Customer</th><th>Billing</th><th>Usage from</th><th>to</th><th class="r">Units</th><th class="r">Amount</th></tr></thead>
                    <tbody>
                    @foreach ($uninvoiced as $u)
                        <tr>
                            <td><strong>{{ $u['customer'] }}</strong></td>
                            <td>{{ $u['mode'] === 'prepaid' ? 'Prepaid' : 'Postpaid' }}</td>
                            <td>{{ \Carbon\CarbonImmutable::parse($u['from'])->format('j M') }}</td>
                            <td>{{ \Carbon\CarbonImmutable::parse($u['to'])->format('j M Y') }}</td>
                            <td class="r">{{ number_format($u['minutes'], 2) }}</td>
                            <td class="r"><strong>{{ $u['currency'] }} {{ number_format($u['amount'], 2) }}</strong></td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-filament::section>
</x-filament-panels::page>
