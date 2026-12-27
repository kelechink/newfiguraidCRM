<?php

namespace App\Filament\Resources\Subscriptions;

use App\Filament\Resources\Subscriptions\Pages\CreateSubscription;
use App\Filament\Resources\Subscriptions\Pages\EditSubscription;
use App\Filament\Resources\Subscriptions\Pages\ListSubscriptions;
use App\Filament\Resources\Subscriptions\Schemas\SubscriptionForm;
use App\Filament\Resources\Subscriptions\Tables\SubscriptionsTable;
use App\Models\Subscription;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class SubscriptionResource extends Resource
{
    use \App\Filament\Concerns\Scoped;

    protected static string $module = 'subscriptions';

    protected static array $ownColumns = [];

    protected static ?string $unitColumn = 'unit_id';

    protected static string|\UnitEnum|null $navigationGroup = 'FigureWeb';

    protected static ?int $navigationSort = 1;

    protected static ?string $navigationLabel = 'Subscriptions & renewals';

    protected static ?string $model = Subscription::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-arrow-path-rounded-square';

    protected static ?string $recordTitleAttribute = 'name';

    /** Unit staff see customer services only. What Figuraid itself pays vendors stays with people who have company-wide access. */
    private static function customerSideOnly(): bool
    {
        return \App\Authz\Access::scope(auth()->user(), static::$module) !== 'all';
    }

    public static function getEloquentQuery(): Builder
    {
        $q = \App\Authz\Access::scopeQuery(parent::getEloquentQuery(), auth()->user(), static::$module, static::$ownColumns, static::$unitColumn);

        return static::customerSideOnly() ? $q->where('side', 'customer') : $q;
    }

    public static function canView(Model $record): bool
    {
        return \App\Authz\Access::allows(auth()->user(), static::$module, 'view', $record, static::$ownColumns, static::$unitColumn)
            && (! static::customerSideOnly() || $record->side === 'customer');
    }

    public static function form(Schema $schema): Schema
    {
        return SubscriptionForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return SubscriptionsTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListSubscriptions::route('/'),
            'create' => CreateSubscription::route('/create'),
            'edit' => EditSubscription::route('/{record}/edit'),
        ];
    }
}
