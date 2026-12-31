<?php

namespace App\Filament\Resources\Deals\Schemas;

use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Textarea;
use Filament\Schemas\Schema;

class DealForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('unit_id')
                    ->relationship('unit', 'name')
                    ->required(),
                Select::make('pipeline_id')
                    ->relationship('pipeline', 'name')
                    ->live()
                    ->afterStateUpdated(fn (Set $set) => $set('stage_id', null))
                    ->required(),
                Select::make('stage_id')
                    ->label('Stage')
                    // Only the stages of the chosen pipeline, in pipeline order.
                    ->relationship('stage', 'name', fn ($query, Get $get) => $query->when($get('pipeline_id'), fn ($q, $p) => $q->where('pipeline_id', $p))->orderBy('position'))
                    ->required(),
                Select::make('contact_id')
                    ->relationship('contact', 'display_name')
                    ->searchable()
                    ->preload(),
                \App\Filament\Resources\Companies\CompanyResource::companySelect(),
                Select::make('owner_id')
                    ->relationship('owner', 'name'),
                TextInput::make('title')
                    ->required(),
                TextInput::make('value')
                    ->required()
                    ->numeric()
                    ->default(0.0),
                TextInput::make('currency')
                    ->required()
                    ->default('NGN'),
                TextInput::make('status')
                    ->required()
                    ->default('open'),
                DatePicker::make('expected_close_on'),
                TextInput::make('next_action')
                    ->default(null),
                DatePicker::make('next_action_on'),
                TagsInput::make('tags')
                    ->columnSpanFull(),
                TextInput::make('source')
                    ->maxLength(120)
                    ->default(null),
                Select::make('lost_reason_id')
                    ->relationship('lostReason', 'label')
                    ->default(null),
                Textarea::make('lost_note')
                    ->default(null)
                    ->columnSpanFull(),
                DateTimePicker::make('won_at'),
                DateTimePicker::make('lost_at'),
            ]);
    }
}
