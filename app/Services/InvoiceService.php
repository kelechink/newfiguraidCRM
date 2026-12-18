<?php

namespace App\Services;

use App\Domain\Money;
use App\Models\Invoice;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class InvoiceService
{
    /** FIG-WEB-2026-0001 / Q-… / CN-… numbering per unit and year, gap-free under a row lock. */
    public static function nextNumber(string $unitCode, string $kind = 'invoice'): string
    {
        $prefix = ['invoice' => 'FIG', 'quote' => 'Q', 'credit' => 'CN'][$kind].'-'.(['TELECOM' => 'TEL', 'FIGUREWEB' => 'WEB', 'ACADEMY' => 'ACA', 'PROCUREMENT' => 'PRO'][$unitCode] ?? strtoupper(substr($unitCode, 0, 3))).'-'.now()->year.'-';

        return DB::transaction(function () use ($prefix) {
            $last = Invoice::withTrashed()->where('number', 'like', "$prefix%")->lockForUpdate()->orderByDesc('number')->value('number');
            $n = $last ? ((int) substr($last, -4)) + 1 : 1;

            return $prefix.str_pad((string) $n, 4, '0', STR_PAD_LEFT);
        });
    }

    public static function recalc(Invoice $inv, float $whtPct = 0): void
    {
        $lines = $inv->lines()->get();
        $t = Money::invoiceTotals($lines->map(fn ($l) => ['quantity' => (float) $l->quantity, 'unit_price' => (float) $l->unit_price, 'vatable' => (bool) $l->vatable])->all(), Money::VAT_PCT, $whtPct);
        foreach ($lines as $i => $l) {
            if ((float) $l->amount !== $t['lines'][$i]) {
                $l->forceFill(['amount' => $t['lines'][$i]])->save();
            }
        }
        if ($inv->currency !== 'NGN' && (float) $inv->fx_rate === 1.0) {
            $inv->fx_rate = FxService::rate($inv->currency, $inv->issue_date?->toDateString()) ?? 1;
        }
        $inv->forceFill(['subtotal' => $t['subtotal'], 'vat' => $t['vat'], 'wht' => $t['wht'], 'total' => $t['total']])->save();
    }

    public static function applyPayment(Invoice $inv, float $amount): void
    {
        $paid = Money::r2((float) $inv->amount_paid + $amount);
        $inv->forceFill(['amount_paid' => $paid, 'status' => Money::invoiceStatus((float) $inv->total, $paid, CarbonImmutable::parse($inv->due_date), CarbonImmutable::now(), $inv->status)])->save();
    }

    /**
     * Record money received against an invoice. $received is in $receivedCurrency (the invoice currency, or NGN for a
     * foreign-currency invoice paid in naira at $rate ₦ per unit). Fees the payer deducted (bank, service, transfer) can be
     * accepted: they count towards the invoice and are booked as a Bank charges expense, so the books show what really came in.
     * With $settlesInFull, any small shortfall is treated as such fees and the invoice is marked paid.
     *
     * @return array{payment: \App\Models\Payment, fees_ngn: float, applied: float}
     */
    public static function recordPayment(Invoice $inv, \App\Models\User $by, float $received, string $receivedCurrency, ?float $rate, float $fees, bool $settlesInFull, string $reference, string $method, \DateTimeInterface $paidAt): array
    {
        return DB::transaction(function () use ($inv, $by, $received, $receivedCurrency, $rate, $fees, $settlesInFull, $reference, $method, $paidAt) {
            $inv->refresh();
            $converted = $receivedCurrency !== $inv->currency;
            if ($converted && ($receivedCurrency !== 'NGN' || ! $rate || $rate <= 0)) {
                throw new \RuntimeException('Give the exchange rate (₦ per '.$inv->currency.') used for this payment.');
            }
            $toInv = fn (float $v) => Money::r2($converted ? $v / $rate : $v);
            $toNgn = fn (float $v) => Money::r2($inv->currency === 'NGN' && ! $converted ? $v : ($converted ? $v : $v * (float) $inv->fx_rate));
            $outstanding = Money::r2((float) $inv->total - (float) $inv->amount_paid);
            $receivedInv = $toInv($received);
            $feesInv = $toInv($fees);
            if ($settlesInFull && $receivedInv + $feesInv < $outstanding) {
                $feesInv = Money::r2($outstanding - $receivedInv);
                $fees = $converted ? Money::r2($outstanding * $rate - $received) : $feesInv; // exact naira gap, e.g. 686,190 − 684,268
            }
            if ($receivedInv <= 0) {
                throw new \RuntimeException('Enter the amount received.');
            }
            $payment = \App\Models\Payment::create([
                'unit_id' => $inv->unit_id, 'invoice_id' => $inv->id, 'contact_id' => $inv->contact_id, 'gateway' => $method, 'reference' => $reference,
                'amount' => $receivedInv, 'currency' => $inv->currency, 'amount_ngn' => $toNgn($received), 'paid_at' => $paidAt, 'status' => 'confirmed',
                'verified_with_gateway' => true, 'meta' => array_filter(['received' => $received, 'received_currency' => $receivedCurrency, 'rate' => $converted ? $rate : null, 'fees' => $fees ?: null, 'recorded_by' => $by->name]),
            ]);
            if ($converted) {
                $inv->forceFill(['fx_rate' => $rate])->save();
            }
            if ($inv->status === 'draft') {
                $inv->forceFill(['status' => 'sent'])->save();
            }
            $feesNgn = $fees > 0 ? $toNgn($fees) : 0.0;
            if ($feesNgn > 0) {
                $e = new \App\Models\Expense(['unit_id' => $inv->unit_id, 'category_id' => \App\Models\ExpenseCategory::where('name', 'Bank charges')->value('id'), 'currency' => 'NGN', 'amount' => $feesNgn, 'date' => CarbonImmutable::parse($paidAt)->toDateString(),
                    'description' => 'Fees on payment of '.$inv->number.' ('.($inv->carrier?->name ?? $inv->contact?->display_name ?? 'customer').') – deducted by the payer, accepted · ref '.$reference]);
                $e->forceFill(['amount_ngn' => $feesNgn, 'fx_rate' => 1, 'status' => 'paid', 'requested_by_id' => $by->id, 'approved_by_id' => $by->id, 'approved_at' => now(), 'paid_at' => $paidAt])->save();
            }
            self::applyPayment($inv, Money::r2($receivedInv + ($fees > 0 ? $feesInv : 0)));

            return ['payment' => $payment, 'fees_ngn' => $feesNgn, 'applied' => Money::r2($receivedInv + ($fees > 0 ? $feesInv : 0))];
        });
    }

    /** Quote accepted by e-signature → invoice. */
    public static function convertQuote(Invoice $quote): Invoice
    {
        return DB::transaction(function () use ($quote) {
            $inv = $quote->replicate(['number', 'public_token', 'signature_name', 'signed_at', 'signed_ip']);
            $inv->forceFill(['kind' => 'invoice', 'number' => self::nextNumber($quote->unit->code), 'status' => 'sent', 'issue_date' => today(), 'due_date' => today()->addDays(14), 'public_token' => Str::random(40), 'amount_paid' => 0, 'signature_name' => null, 'signed_at' => null, 'signed_ip' => null])->save();
            foreach ($quote->lines as $l) {
                $inv->lines()->create($l->only(['description', 'quantity', 'unit_price', 'cost_price', 'vatable', 'amount']));
            }
            $quote->forceFill(['status' => 'accepted'])->save();

            return $inv;
        });
    }
}
