<?php

namespace App\Filament\Resources\Expenses\Schemas;

use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Schema;

class ExpenseForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                DatePicker::make('date')->label('Expense date')
                    ->required()
                    ->default(today())
                    ->maxDate(today())
                    ->native(false)->displayFormat('j M Y')
                    ->helperText('The day the money was spent or the bill was issued, not the day you are entering it.'),
                Select::make('unit_id')
                    ->relationship('unit', 'name')
                    ->required(),
                Select::make('category_id')
                    ->relationship('category', 'name')
                    ->default(null),
                Select::make('vendor_id')
                    ->relationship('vendor', 'name'),
                TextInput::make('description')
                    ->required(),
                TextInput::make('amount')
                    ->required()
                    ->numeric(),
                TextInput::make('currency')
                    ->required()
                    ->default('NGN'),
                TextInput::make('vat')
                    ->required()
                    ->numeric()
                    ->default(0.0),
                TextInput::make('wht')
                    ->required()
                    ->numeric()
                    ->default(0.0),
                DatePicker::make('due_date')->label('Due date')->helperText('Only if it is a bill to be paid later.'),
                Select::make('receipt_file_id')
                    ->relationship('receiptFile', 'id'),
            ]);
    }
}
