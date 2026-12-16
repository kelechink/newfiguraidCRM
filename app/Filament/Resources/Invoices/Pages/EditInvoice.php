<?php

namespace App\Filament\Resources\Invoices\Pages;

use Filament\Notifications\Notification;

use App\Filament\Resources\Invoices\InvoiceResource;
use App\Services\InvoiceService;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Support\Facades\Mail;

class EditInvoice extends EditRecord
{
    protected static string $resource = InvoiceResource::class;

    protected function afterSave(): void
    {
        InvoiceService::recalc($this->record);
    }

    protected function getHeaderActions(): array
    {
        $r = $this->record;

        return [
            Action::make('link')->label($r->kind === 'quote' ? 'Copy signing link' : 'Customer link')->icon('heroicon-o-link')->color('gray')
                ->modalContent(fn () => new \Illuminate\Support\HtmlString('<p style="word-break:break-all">'.e(route('quote.show', $r->public_token)).'</p>'))->modalSubmitAction(false),
            Action::make('pdf')->label('PDF')->icon('heroicon-o-document-arrow-down')->color('gray')
                ->action(fn () => response()->streamDownload(fn () => print(\Barryvdh\DomPDF\Facade\Pdf::loadView('pdf.invoice', ['q' => $r->load('lines', 'unit', 'contact', 'carrier')])->output()), "$r->number.pdf")),
            Action::make('verifySend')->label('Verify against switch & send')->icon('heroicon-o-check-badge')->color('success')
                ->visible(fn () => $r->carrier_id && $r->status === 'draft' && ! $r->emailed_at && \App\Models\TrafficEntry::where('invoice_id', $r->id)->exists()
                    && \App\Authz\Access::can(auth()->user(), 'telecom.billing', 'create'))
                ->modalHeading(fn () => "Check {$r->number} against the switch, then send")
                ->modalDescription(fn () => 'Invoice usage: '.\App\Services\InvoiceDelivery::usageSummary($r).'. Type the switch traffic summary totals for this period. If they differ by more than a second or a cent, nothing is sent.')
                ->modalSubmitActionLabel('Approve & email invoice')
                ->fillForm(fn () => ['rate' => $r->source_rate ? (float) $r->source_rate : null] + \App\Services\InvoiceDelivery::draft($r))
                ->schema([
                    \Filament\Forms\Components\TextInput::make('switch_duration')->label('Switch DUR total (min:sec, e.g. 20197:16)')->placeholder('20197:16')
                        ->regex('/^\s*\d[\d,]*:[0-5]?\d(:[0-5]?\d)?\s*$/')->required(fn () => \App\Models\TrafficEntry::where('invoice_id', $r->id)->where('route_type', '!=', 'sms')->exists()),
                    \Filament\Forms\Components\TextInput::make('switch_amount')->label(fn () => 'Switch SELL total ('.($r->source_currency ?: $r->currency).')')->numeric()->required(),
                    \Filament\Forms\Components\TextInput::make('rate')->label(fn () => '₦ per '.$r->source_currency.' (today\'s rate)')->numeric()->visible(fn () => (bool) $r->source_currency)
                        ->helperText('Change it to re-price the invoice at a newer rate before sending.'),
                    \Filament\Forms\Components\TextInput::make('to')->label('To')->required()->helperText('Carrier billing address(es), comma-separated.'),
                    \Filament\Forms\Components\TextInput::make('cc')->label('Cc'),
                    \Filament\Forms\Components\TextInput::make('subject')->required(),
                    \Filament\Forms\Components\Textarea::make('body')->rows(14)->required()->helperText('The invoice PDF is attached automatically. A copy goes to billing@figuraid.com.'),
                    \Filament\Forms\Components\Checkbox::make('confirm')->label('I have checked the units and amount on the switch for this period')->accepted(),
                ])
                ->action(function (array $data, Action $action) use ($r) {
                    try {
                        app(\App\Services\InvoiceDelivery::class)->approveAndSend($r, auth()->user(), $data);
                    } catch (\Throwable $e) {
                        Notification::make()->title('Not sent')->body($e->getMessage())->danger()->persistent()->send();
                        $action->halt();
                    }
                    Notification::make()->title("{$r->number} approved and emailed")->success()->send();
                }),
            Action::make('send')->label('Email to customer')->icon('heroicon-o-envelope')->requiresConfirmation()
                ->visible(fn () => (bool) ($r->contact?->email))
                ->action(function () use ($r) {
                    Mail::raw("Hello,\n\nPlease find your ".($r->kind === 'quote' ? 'quote' : 'invoice')." {$r->number} for {$r->currency} ".number_format($r->total, 2).".\nView".($r->kind === 'quote' ? ' and sign' : '').": ".route('quote.show', $r->public_token)."\n\nFiguraid", fn ($m) => $m->to($r->contact->email)->subject(($r->kind === 'quote' ? 'Quote ' : 'Invoice ').$r->number)->from(config('mailboxes.send_as.invoices'), 'Figuraid Billing')->replyTo(config('mailboxes.send_as.invoices')));
                    if ($r->status === 'draft') {
                        $r->forceFill(['status' => 'sent'])->save();
                    }
                }),
            DeleteAction::make(),
        ];
    }
}
