<?php

namespace App\Filament\Concerns;

use App\Authz\Access;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Server-side permission + scope checks for every Filament resource (deny by default).
 * Each resource declares: $module, $ownColumns (user-id columns meaning "mine"), $unitColumn.
 */
trait Scoped
{
    /**
     * Filament checks pages and actions (create, edit, delete, bulk delete…) through this method, not through the
     * can*() helpers. Route every check through our permissions so a button or URL is never allowed by default.
     */
    public static function getAuthorizationResponse(string|\UnitEnum $action, ?Model $record = null): Response
    {
        $a = $action instanceof \BackedEnum ? (string) $action->value : ($action instanceof \UnitEnum ? $action->name : $action);
        $ok = match ($a) {
            'viewAny' => static::canViewAny(),
            'view' => $record ? static::canView($record) : static::canViewAny(),
            'create', 'replicate' => static::canCreate(),
            'update', 'reorder' => $record ? static::canEdit($record) : Access::can(auth()->user(), static::$module, 'edit'),
            'delete', 'forceDelete' => $record ? static::canDelete($record) : static::canDeleteAny(),
            'deleteAny', 'forceDeleteAny' => static::canDeleteAny(),
            'restore' => $record ? static::canRestore($record) : static::canRestoreAny(),
            'restoreAny' => static::canRestoreAny(),
            default => false,
        };

        return $ok ? Response::allow() : Response::deny();
    }

    public static function getEloquentQuery(): Builder
    {
        return Access::scopeQuery(parent::getEloquentQuery(), auth()->user(), static::$module, static::$ownColumns, static::$unitColumn);
    }

    public static function canViewAny(): bool
    {
        return Access::can(auth()->user(), static::$module, 'view');
    }

    public static function canView(Model $record): bool
    {
        return Access::allows(auth()->user(), static::$module, 'view', $record, static::$ownColumns, static::$unitColumn);
    }

    public static function canCreate(): bool
    {
        return Access::can(auth()->user(), static::$module, 'create');
    }

    public static function canEdit(Model $record): bool
    {
        return Access::allows(auth()->user(), static::$module, 'edit', $record, static::$ownColumns, static::$unitColumn);
    }

    public static function canDelete(Model $record): bool
    {
        return Access::allows(auth()->user(), static::$module, 'delete', $record, static::$ownColumns, static::$unitColumn);
    }

    public static function canDeleteAny(): bool
    {
        return Access::can(auth()->user(), static::$module, 'delete');
    }

    public static function canForceDelete(Model $record): bool
    {
        return static::canDelete($record);
    }

    public static function canForceDeleteAny(): bool
    {
        return static::canDeleteAny();
    }

    public static function canRestore(Model $record): bool
    {
        return static::canEdit($record);
    }

    public static function canRestoreAny(): bool
    {
        return Access::can(auth()->user(), static::$module, 'edit');
    }
}
