<?php

namespace App\Filament\Resources\Carriers\Schemas;

use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class CarrierForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->columns(2)->components([
            Section::make('Carrier')->columns(3)->columnSpanFull()->schema([
                TextInput::make('name')->required(),
                Select::make('role')->options(['customer' => 'Customer (we bill them)', 'vendor' => 'Vendor (they bill us)', 'both' => 'Both'])->required(),
                TextInput::make('country'),
                Select::make('status')->options(['testing' => 'Testing', 'active' => 'Active', 'suspended' => 'Suspended', 'closed' => 'Closed'])->default('testing')->required(),
                Select::make('kyc_status')->label('KYC')->options(['pending' => 'Pending', 'verified' => 'Verified', 'rejected' => 'Rejected'])->default('pending')->required(),
                Select::make('account_manager_id')->relationship('accountManager', 'name')->searchable()->preload(),
                Select::make('contact_id')->relationship('contact', 'display_name')->searchable(),
                TextInput::make('rate_email')->email()->label('Rate-sheet sender email'),
            ]),
            Section::make('Billing')->columns(3)->columnSpanFull()->schema([
                Select::make('currency')->options(['USD' => 'USD', 'EUR' => 'EUR', 'GBP' => 'GBP', 'NGN' => 'NGN'])->default('USD')->required(),
                Select::make('billing_mode')->options(['prepaid' => 'Prepaid (recommended for new carriers)', 'postpaid' => 'Postpaid (credit limit)'])->default('prepaid')->required(),
                Select::make('billing_cycle')->label('Cycle / payment days')->options(['7/3' => '7/3 weekly', '7/4' => '7/4 weekly', '15/5' => '15/5', '30/15' => '30/15 monthly'])->default('7/3')->required(),
                DatePicker::make('cycle_anchor')->label('First cycle starts')->helperText('Defaults to the day the carrier was added.'),
                TextInput::make('increment_first')->numeric()->default(60)->required(),
                TextInput::make('increment_next')->numeric()->default(60)->required(),
                TextInput::make('credit_limit')->numeric()->default(0)->helperText('Postpaid: warns at 80%, flags at 100%.'),
                TextInput::make('low_balance_threshold')->numeric()->default(0)->helperText('Prepaid: warn when the balance falls below this.'),
                Select::make('settle_currency')->label('Bill in')->options(['NGN' => 'Naira, converted at the day\'s parallel rate (VAT on the naira amount)'])->placeholder('The rate-deck currency')
                    ->helperText('For customers who pay a USD-priced deck in naira.'),
                Placeholder::make('balance')->label('Prepaid balance')->content(fn ($record) => $record ? $record->currency.' '.number_format((float) $record->prepaid_balance, 2).($record->suspended_at ? ' — SUSPEND on switch' : '') : '—'),
            ]),
            Section::make('Invoices by email')->columns(3)->columnSpanFull()
                ->description('At the end of each cycle the invoice is created at about 01:10, the telecom team is asked to check it against the switch and approve by 12:00, and it is then emailed here with the PDF attached.')
                ->schema([
                    TextInput::make('billing_email')->label('Send invoices to')->helperText('Their billing/finance address from the contract.'),
                    Textarea::make('billing_cc')->label('Cc')->rows(2)->helperText('Other addresses, separated by commas.'),
                    \Filament\Forms\Components\Toggle::make('auto_invoice')->label('Automatic cycle invoices')->helperText('Off: cycle invoices are still created and checked, but you send them yourself.'),
                ]),
            Textarea::make('notes')->columnSpanFull(),
        ]);
    }
}
