<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\TrafficEntry;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Mail;
use RuntimeException;

/**
 * Releases cycle invoices to carriers: someone checks the units and amount against the switch, approves,
 * and the invoice (PDF attached) is emailed to the carrier's billing team. Nothing goes out unapproved.
 */
class InvoiceDelivery
{
    /** Who checks invoices against the switch. */
    public const REVIEWERS = ['telecom_head', 'telecom_ops', 'admin', 'super_admin'];

    public static function askForReview(Invoice $inv, string $prefix = 'Verify'): void
    {
        $c = $inv->carrier;
        [$to] = $c?->invoiceRecipients() ?? [[]];
        $by = $inv->review_due_at?->format('H:i, D j M') ?? 'today';
        Ops::notifyRoles(self::REVIEWERS, "$prefix {$inv->number} against the switch",
            ($c?->name ?? 'Carrier').': '.self::usageSummary($inv).'. Check the units and amount on the switch and approve by '.$by.'; it is then emailed to '.($to ? implode(', ', $to) : 'the carrier (no billing email set!)').'.',
            "/app/invoices/{$inv->id}/edit", true);
    }

    /** "20,197:16 · USD 605.92" from the usage on the invoice. */
    public static function usageSummary(Invoice $inv): string
    {
        $q = TrafficEntry::where('invoice_id', $inv->id);
        $cur = $inv->source_currency ?: $inv->currency;

        return TelecomUsage::clock((float) (clone $q)->sum('minutes')).' · '.$cur.' '.number_format((float) (clone $q)->sum('revenue'), 2).($inv->source_currency ? ' = '.$inv->currency.' '.number_format((float) $inv->total, 2).' with VAT' : '');
    }

    /** Default email for an invoice. */
    public static function draft(Invoice $inv): array
    {
        $c = $inv->carrier;
        [$to, $cc] = $c?->invoiceRecipients() ?? [[], []];
        $q = TrafficEntry::where('invoice_id', $inv->id);
        $first = (clone $q)->min('date');
        $last = (clone $q)->max('date');
        $period = $first ? CarbonImmutable::parse($first)->format('j').'–'.CarbonImmutable::parse($last)->format('j F Y') : $inv->issue_date->format('F Y');
        $money = fn ($v) => $inv->currency.' '.number_format((float) $v, 2);
        $body = 'Dear '.($c?->name ?? 'Customer')." Finance Team,\n\n"
            ."Please find attached invoice {$inv->number} for traffic carried from $period".($c?->billing_cycle ? " ({$c->billing_cycle} billing cycle)" : '').".\n\n"
            ."Summary:\n- Period: $period\n- Traffic: ".self::usageSummary($inv)."\n- Subtotal: ".$money($inv->subtotal)."\n"
            .((float) $inv->vat > 0 ? '- VAT (7.5%): '.$money($inv->vat)."\n" : '')
            .'- Invoice total: '.$money($inv->total)."\n"
            .($inv->currency !== 'NGN' && (float) $inv->fx_rate > 1 ? '- Naira equivalent: NGN '.number_format((float) $inv->total * (float) $inv->fx_rate, 2)."\n" : '')
            .'- Due date: '.$inv->due_date->format('j F Y')."\n\n"
            .'View online: '.route('quote.show', $inv->public_token)."\n\n"
            ."Please pay by bank transfer to the Figuraid Ltd account shown on the invoice, quoting {$inv->number} as the payment reference. All bank and intermediary charges are borne by the payer.\n\n"
            ."Kindly confirm receipt, and let us know by return if you have any query on the traffic figures.\n\nBest regards,\nFiguraid Billing\nFiguraid Ltd · billing@figuraid.com";

        return ['to' => implode(', ', $to), 'cc' => implode(', ', $cc), 'subject' => "Invoice {$inv->number} – ".($c?->name ?? 'Figuraid')." – traffic $period", 'body' => $body];
    }

    /**
     * Check the switch figures, approve and email the invoice. Refuses (nothing sent) when the switch differs by more
     * than a second or a cent, so the usage gets corrected first.
     *
     * @param  array{switch_duration:?string, switch_amount:float|string, rate?:float|string|null, to:string, cc?:?string, subject:string, body:string}  $d
     */
    public function approveAndSend(Invoice $inv, User $by, array $d): void
    {
        if ($inv->status !== 'draft' || $inv->emailed_at) {
            throw new RuntimeException("{$inv->number} has already been sent.");
        }
        $q = TrafficEntry::where('invoice_id', $inv->id);
        $ours = ['minutes' => (float) (clone $q)->sum('minutes'), 'amount' => round((float) (clone $q)->sum('revenue'), 2)];
        if (filled($d['switch_duration'] ?? null)) {
            $theirs = TelecomUsage::parseDuration($d['switch_duration']);
            if (abs($theirs - $ours['minutes']) > 0.02) {
                throw new RuntimeException('Units differ: the switch shows '.TelecomUsage::clock($theirs).', the invoice has '.TelecomUsage::clock($ours['minutes']).'. Correct the usage first (delete this draft, fix the days in Usage, then generate again).');
            }
        }
        $cur = $inv->source_currency ?: $inv->currency;
        if (abs((float) $d['switch_amount'] - $ours['amount']) > 0.01) {
            throw new RuntimeException("Amount differs: the switch shows $cur ".number_format((float) $d['switch_amount'], 2).", the invoice usage is $cur ".number_format($ours['amount'], 2).'. Correct the usage first.');
        }
        $to = $this->emails($d['to']);
        if (! $to) {
            throw new RuntimeException('Add the carrier\'s billing email first.');
        }
        $cc = array_values(array_diff($this->emails($d['cc'] ?? ''), $to));
        // A reviewer may update the conversion rate (e.g. to today's parallel rate) before release.
        if ($inv->source_currency && filled($d['rate'] ?? null) && abs((float) $d['rate'] - (float) $inv->source_rate) >= 0.0001) {
            $inv->forceFill(['source_rate' => (float) $d['rate']])->save();
            TelecomUsage::priceLines($inv, (clone $q)->get(), $inv->carrier);
            $inv->refresh();
        }
        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('pdf.invoice', ['q' => $inv->load('lines', 'unit', 'contact', 'carrier')])->output();
        Mail::raw($d['body'], function ($m) use ($to, $cc, $d, $inv, $pdf) {
            $from = config('mailboxes.send_as.invoices');
            $m->to($to)->cc($cc)->bcc($from)->subject($d['subject'])->from($from, 'Figuraid Billing')->replyTo($from)
                ->attachData($pdf, "{$inv->number}.pdf", ['mime' => 'application/pdf']);
        });
        $inv->forceFill(['status' => 'sent', 'review_status' => 'approved', 'verified_by_id' => $by->id, 'verified_at' => now(),
            'switch_duration' => $d['switch_duration'] ?? null, 'switch_amount' => (float) $d['switch_amount'], 'emailed_at' => now(), 'emailed_to' => implode(', ', array_merge($to, $cc))])->save();
        Ops::notifyRoles(['finance', 'admin', 'super_admin'], "{$inv->number} sent to {$inv->carrier?->name}", 'Checked against the switch by '.$by->name.' and emailed to '.implode(', ', $to).'. Total '.$inv->currency.' '.number_format((float) $inv->total, 2).', due '.$inv->due_date->format('j M').'.', "/app/invoices/{$inv->id}/edit");
    }

    /** Hourly from 09:00: remind reviewers; warn admins when the 12:00 deadline is close or missed. */
    public function remind(?CarbonImmutable $now = null): int
    {
        $now ??= CarbonImmutable::now();
        $n = 0;
        foreach (Invoice::where('review_status', 'pending')->where('status', 'draft')->get() as $inv) {
            $due = $inv->review_due_at ? CarbonImmutable::parse($inv->review_due_at) : null;
            if ($due && $now->gt($due)) {
                Ops::notifyRoles(['admin', 'super_admin', 'telecom_head'], "OVERDUE: {$inv->number} not yet sent", ($inv->carrier?->name ?? 'Carrier').' invoice missed the '.$due->format('H:i D j M').' deadline. Check it against the switch and approve now.', "/app/invoices/{$inv->id}/edit", true);
            } else {
                self::askForReview($inv, $due && $now->diffInMinutes($due, false) <= 60 ? 'Last hour: verify' : 'Reminder: verify');
            }
            $n++;
        }

        return $n;
    }

    private function emails(?string $v): array
    {
        return collect(preg_split('/[\s,;]+/', (string) $v))->map(fn ($e) => strtolower(trim($e)))->filter(fn ($e) => filter_var($e, FILTER_VALIDATE_EMAIL))->unique()->values()->all();
    }
}
