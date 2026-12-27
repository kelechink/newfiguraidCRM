<x-filament-panels::page>
<style>.sb-t{width:100%;border-collapse:collapse;font-size:14px}.sb-t td,.sb-t th{padding:9px 8px;border-bottom:1px solid rgba(127,127,127,.18);text-align:left}.sb-t .r{text-align:right;font-variant-numeric:tabular-nums;white-space:nowrap}.sb-bar{height:8px;min-width:70px;border-radius:9px;background:rgba(127,127,127,.2);overflow:hidden}.sb-bar i{display:block;height:100%;background:#0b6f9e}.sb-bar i.ok{background:#16a34a}</style>
<div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap">
  <select wire:model.live="week" aria-label="Week" style="border-radius:10px;border:1px solid rgba(127,127,127,.35);padding:8px 10px;background:transparent">@foreach($weeks as $k => $l)<option value="{{ $k }}">{{ $l }}</option>@endforeach</select>
  <span style="opacity:.7;font-size:13px">Counted from recorded work. If a conversation isn't logged on the customer's page, it doesn't count.</span>
</div>
@forelse($people as $targets)
<x-filament::section :heading="$targets->first()->user->name" :description="$targets->filter(fn ($t) => $t->achieved >= $t->target)->count().' of '.$targets->count().' targets met'">
  <table class="sb-t">@foreach($targets as $t)@php($pct = $t->target > 0 ? min(100, $t->achieved / $t->target * 100) : 100)
    <tr><td>{{ $t->label ?: (\App\Services\TargetProgress::METRICS[$t->metric] ?? $t->metric) }}</td><td style="width:35%"><div class="sb-bar"><i class="{{ $pct >= 100 ? 'ok' : '' }}" style="width:{{ round($pct) }}%"></i></div></td><td class="r"><strong>{{ (float) $t->achieved }}</strong> of {{ (float) $t->target }}</td></tr>@endforeach</table>
</x-filament::section>
@empty
<x-filament::section>No targets are set for this week. Managers add them under Today → Targets.</x-filament::section>
@endforelse
@if($videos->isNotEmpty())
<x-filament::section heading="Videos posted">
  <table class="sb-t">@foreach($videos as $v)<tr><td><a href="{{ $v->data['url'] }}" target="_blank" rel="noopener noreferrer" style="text-decoration:underline">{{ $v->summary }}</a></td><td>{{ $v->actor?->name }}</td><td class="r">{{ $v->occurred_at->format('j M') }}</td></tr>@endforeach</table>
</x-filament::section>
@endif
</x-filament-panels::page>
