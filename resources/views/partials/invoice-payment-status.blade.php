{{-- Payment status for customers: shown on the public invoice link and the PDF. Expects $q (an invoice). --}}
@php
    $paid = (float) $q->amount_paid;
    $balance = max(0, round((float) $q->total - $paid, 2));
    $state = $balance <= 0.005 ? 'paid' : ($paid > 0 ? 'part' : (($q->due_date && $q->due_date->lt(today()) && $q->status !== 'draft') ? 'overdue' : 'due'));
    $label = ['paid' => 'PAID', 'part' => 'PART PAID', 'overdue' => 'OVERDUE', 'due' => 'PAYMENT DUE'][$state];
    $colour = ['paid' => '#0a7d3b', 'part' => '#b26a00', 'overdue' => '#b3261e', 'due' => '#1f4fb2'][$state];
    $payments = $q->payments()->where('status', 'confirmed')->orderBy('paid_at')->get();
@endphp
@if($q->kind !== 'quote' && $q->status !== 'void')
<div style="margin:16px 0;padding:12px 14px;border:2px solid {{ $colour }};border-radius:8px">
  <div style="font-weight:700;font-size:18px;color:{{ $colour }};letter-spacing:.04em">{{ $label }}</div>
  @if($state === 'paid')
    <div>Payment received in full{{ $payments->last() ? ' on '.$payments->last()->paid_at->format('j M Y') : '' }}. Thank you.</div>
  @elseif($state === 'part')
    <div>Payment received: {{ $q->currency }} {{ number_format($paid, 2) }}. Balance due: <strong>{{ $q->currency }} {{ number_format($balance, 2) }}</strong> by {{ $q->due_date->format('j M Y') }}.</div>
  @else
    <div>Amount due: <strong>{{ $q->currency }} {{ number_format($balance, 2) }}</strong> by {{ $q->due_date->format('j M Y') }}.</div>
  @endif
  @if($payments->isNotEmpty())
  <table style="width:100%;margin-top:8px;border-collapse:collapse;font-size:13px">
    <thead><tr><th style="text-align:left">Received</th><th style="text-align:left">Method</th><th style="text-align:left">Reference</th><th style="text-align:right">Amount</th></tr></thead>
    <tbody>
    @foreach($payments as $p)
      @php($m = (array) $p->meta)
      <tr>
        <td>{{ $p->paid_at->format('j M Y') }}</td>
        <td>{{ ucfirst($p->gateway === 'bank' ? 'bank transfer' : $p->gateway) }}</td>
        <td>…{{ substr($p->reference, -6) }}</td>
        <td style="text-align:right">{{ $p->currency }} {{ number_format((float) $p->amount, 2) }}@if(($m['received_currency'] ?? null) === 'NGN' && $p->currency !== 'NGN')<br><span style="color:#666">₦{{ number_format((float) $p->amount_ngn, 2) }} at ₦{{ number_format((float) ($m['rate'] ?? 0), 2) }}/{{ $p->currency }}</span>@endif</td>
      </tr>
    @endforeach
    @php($feeNote = $payments->map(fn ($p) => (array) $p->meta)->sum(fn ($m) => (float) ($m['fees'] ?? 0)))
    @if($feeNote > 0)
      <tr><td colspan="4" style="color:#666">Bank/transaction fees of ₦{{ number_format($feeNote, 2) }} deducted by the payer were accepted towards this invoice.</td></tr>
    @endif
    </tbody>
    <tfoot><tr><th colspan="3" style="text-align:right">Total paid</th><th style="text-align:right">{{ $q->currency }} {{ number_format($paid, 2) }}</th></tr>
    <tr><th colspan="3" style="text-align:right">Balance due</th><th style="text-align:right">{{ $q->currency }} {{ number_format($balance, 2) }}</th></tr></tfoot>
  </table>
  @endif
</div>
@endif
