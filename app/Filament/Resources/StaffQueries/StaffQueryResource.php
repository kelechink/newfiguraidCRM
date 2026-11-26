<?php

namespace App\Filament\Resources\StaffQueries;

use App\Authz\Access;
use App\Filament\Resources\StaffQueries\Pages\ManageStaffQueries;
use App\Models\StaffQuery;
use App\Models\User;
use App\Services\Ops;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * Staff queries. A unit head queries a member of their own unit; the staff member answers;
 * HR or an admin closes it and records the outcome (any deduction is applied by HR in Deductions, never by the unit head).
 */
class StaffQueryResource extends Resource
{
    use \App\Filament\Concerns\Scoped;

    protected static string $module = 'hr.queries';

    protected static array $ownColumns = ['user_id'];

    protected static ?string $unitColumn = 'unit_id';

    protected static ?string $model = StaffQuery::class;

    protected static string|\UnitEnum|null $navigationGroup = 'Team';

    protected static ?string $navigationLabel = 'Staff queries';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-question-mark-circle';

    protected static ?int $navigationSort = 6;

    /** Who the current user may query: staff in their own unit(s) (everyone for HR / admins), never themselves. */
    public static function queryableStaff(): array
    {
        $me = auth()->user();
        $q = User::where('status', 'active')->where('id', '!=', $me->id)->orderBy('name');
        if (Access::scope($me, 'hr.queries', 'create') !== 'all') {
            $units = $me->unitIds();
            $q->where(fn ($w) => $w->whereIn('primary_unit_id', $units)->orWhereHas('units', fn ($u) => $u->whereIn('business_units.id', $units)));
        }

        return $q->pluck('name', 'id')->all();
    }

    public static function hrDecides(): bool
    {
        return Access::scope(auth()->user(), 'hr.queries', 'edit') === 'all';
    }

    public static function canEdit(Model $record): bool
    {
        return false; // answering and closing use their own actions below
    }

    public static function canDelete(Model $record): bool
    {
        return static::hrDecides() && $record->status === 'open' && ! $record->response;
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            Select::make('user_id')->label('Staff member')->required()->searchable()->options(fn () => static::queryableStaff())
                ->helperText('Only members of your unit. The query also goes to HR.'),
            TextInput::make('subject')->required()->maxLength(150)->placeholder('e.g. Missing usage entries for 24 November'),
            Textarea::make('details')->required()->rows(5)->placeholder('What happened, when, and what you need them to explain.'),
            DatePicker::make('respond_by')->label('Reply by')->required()->default(today()->addDays(2))->minDate(today()),
        ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            TextEntry::make('subject')->weight('bold'),
            TextEntry::make('user.name')->label('Staff member'),
            TextEntry::make('issuedBy.name')->label('Raised by'),
            TextEntry::make('details')->columnSpanFull(),
            TextEntry::make('respond_by')->date()->label('Reply by'),
            TextEntry::make('status')->badge(),
            TextEntry::make('response')->label('Staff response')->placeholder('No response yet')->columnSpanFull(),
            TextEntry::make('outcome')->formatStateUsing(fn ($state) => StaffQuery::OUTCOMES[$state] ?? $state)->placeholder('Not decided'),
            TextEntry::make('hr_note')->label('HR note')->placeholder('—')->visible(fn () => static::hrDecides()),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('created_at')->date('j M Y')->label('Raised')->sortable(),
                TextColumn::make('user.name')->label('Staff member')->searchable(),
                TextColumn::make('subject')->searchable()->limit(60),
                TextColumn::make('issuedBy.name')->label('Raised by'),
                TextColumn::make('respond_by')->date('j M')->label('Reply by')->color(fn ($record) => $record->status === 'open' && $record->respond_by?->isPast() ? 'danger' : null),
                TextColumn::make('status')->badge()->color(fn ($state) => match ($state) { 'open' => 'warning', 'answered' => 'info', default => 'gray' }),
                TextColumn::make('outcome')->formatStateUsing(fn ($state) => StaffQuery::OUTCOMES[$state] ?? $state)->placeholder('—')->toggleable(),
            ])
            ->filters([SelectFilter::make('status')->options(['open' => 'Open', 'answered' => 'Answered', 'closed' => 'Closed'])])
            ->recordActions([
                ViewAction::make(),
                Action::make('respond')->label('Respond')->icon('heroicon-o-chat-bubble-left-ellipsis')->color('primary')
                    ->visible(fn ($record) => $record->user_id === auth()->id() && $record->status === 'open')
                    ->schema([Textarea::make('response')->label('Your response')->required()->rows(6)])
                    ->action(function ($record, array $data) {
                        $record->forceFill(['response' => $data['response'], 'responded_at' => now(), 'status' => 'answered'])->save();
                        $record->issuedBy?->notify(new \App\Notifications\Alert('Query answered', $record->user->name.' answered: '.$record->subject, '/app/staff-queries'));
                        Ops::notifyRoles(['hr'], 'Query answered', $record->user->name.' answered: '.$record->subject, '/app/staff-queries');
                        Notification::make()->title('Response sent')->success()->send();
                    }),
                Action::make('close')->label('Close & record outcome')->icon('heroicon-o-check-badge')->color('success')
                    ->visible(fn ($record) => static::hrDecides() && $record->status !== 'closed')
                    ->schema([
                        Select::make('outcome')->required()->options(StaffQuery::OUTCOMES)->helperText('If a deduction applies, record it in Deductions as well.'),
                        Textarea::make('hr_note')->label('HR note (not shown to the staff member)')->rows(3),
                    ])
                    ->action(function ($record, array $data) {
                        $record->forceFill(['outcome' => $data['outcome'], 'hr_note' => $data['hr_note'] ?? null, 'status' => 'closed', 'closed_by_id' => auth()->id(), 'closed_at' => now()])->save();
                        foreach ([$record->user, $record->issuedBy] as $u) {
                            $u?->notify(new \App\Notifications\Alert('Query closed', $record->subject.': '.StaffQuery::OUTCOMES[$data['outcome']], '/app/staff-queries'));
                        }
                        Notification::make()->title('Query closed')->success()->send();
                    }),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ManageStaffQueries::route('/')];
    }
}
