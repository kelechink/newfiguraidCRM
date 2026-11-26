<?php

namespace App\Filament\Resources\Subscriptions\Schemas;

use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Schema;

class SubscriptionForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('side')->label('Type')
                    ->options(['vendor' => 'Our cost — we pay a vendor (hosting, domains, software, rent)', 'customer' => 'Customer service — we bill a client'])
                    ->required()->default('vendor'),
                Select::make('unit_id')
                    ->relationship('unit', 'name')
                    ->required(),
                Select::make('contact_id')
                    ->relationship('contact', 'id'),
                Select::make('vendor_id')
                    ->relationship('vendor', 'name'),
                TextInput::make('name')
                    ->required(),
                Select::make('kind')->options(\App\Models\Subscription::KINDS)
                    ->required()
                    ->default('hosting'),
                TextInput::make('amount')
                    ->required()
                    ->numeric(),
                TextInput::make('currency')
                    ->required()
                    ->default('NGN'),
                Select::make('cycle')->label('Renews')->options(\App\Models\Subscription::CYCLES)
                    ->required()
                    ->default('monthly'),
                DatePicker::make('next_due_on')->label('Next due / renewal date')
                    ->required(),
                Select::make('status')->options(['active' => 'Active', 'pending' => 'Pending', 'cancelled' => 'Cancelled', 'expired' => 'Expired'])
                    ->required()
                    ->default('active'),
                Toggle::make('auto_renew')
                    ->required(),
                TextInput::make('external_ref')
                    ->default(null),
            ]);
    }
}
