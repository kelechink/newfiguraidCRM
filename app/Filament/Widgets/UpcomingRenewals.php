<?php

namespace App\Filament\Widgets;

use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Subscription;
use App\Services\FxService;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;

/**
 * Super Admin / admin / Finance dashboard: our own recurring costs (hosting, domains, software, internet, rent)
 * that are overdue or due in the next 45 days, with "Mark renewed" to log the payment and roll the date forward.
 */
class UpcomingRenewals extends TableWidget
{
    protected static ?int $sort = 2;

    protected int|string|array $columnSpan = 'full';

    /** Expense category used when a renewal is logged as paid. */
    private const CATEGORY = ['hosting' => 'Hosting & software', 'domain' => 'Hosting & software', 'software' => 'Hosting & software', 'licence' => 'Hosting & software', 'telecom' => 'Internet & telephony', 'rent' => 'Rent & office'];

    public static function canView(): bool
    {
        return (bool) auth()->user()?->isRole('super_admin', 'admin', 'finance');
    }

    public function table(Table $table): Table
    {
        return $table->heading('Renewals & bills due')
            ->description('Hosting, domains, software, internet and rent that are overdue or due in the next 45 days. Reminders go out 30, 14, 7, 3 and 1 days before.')
            ->query(Subscription::query()->with('vendor')->whereIn('side', Subscription::OUR_COSTS)->whereIn('status', ['active', 'pending'])
                ->whereDate('next_due_on', '<=', today()->addDays(45))->orderBy('next_due_on'))
            ->paginated([10, 25])->defaultPaginationPageOption(10)
            ->emptyStateHeading('Nothing due in the next 45 days')
            ->emptyStateDescription('Add recurring costs under FigureWeb → Subscriptions & renewals (type "Our cost").')
            ->columns([
                TextColumn::make('next_due_on')->label('Due')->date('D j M Y')
                    ->description(fn ($record) => match (true) {
                        ($d = (int) today()->diffInDays($record->next_due_on, false)) < 0 => 'Overdue by '.abs($d).' day'.(abs($d) === 1 ? '' : 's'),
                        $d === 0 => 'Due today',
                        default => 'In '.$d.' day'.($d === 1 ? '' : 's'),
                    })
                    ->color(fn ($record) => ($d = (int) today()->diffInDays($record->next_due_on, false)) < 0 ? 'danger' : ($d <= 7 ? 'warning' : null))
                    ->weight('bold'),
                TextColumn::make('name')->label('What')->wrap()->limit(90)->description(fn ($record) => $record->vendor?->name),
                TextColumn::make('amount')->money(fn ($record) => $record->currency)->alignEnd(),
                TextColumn::make('cycle')->label('Renews')->formatStateUsing(fn ($state) => Subscription::CYCLES[$state] ?? ucfirst((string) $state))->badge()->color('gray'),
                TextColumn::make('unit.name')->label('Unit')->toggleable(),
            ])
            ->recordActions([
                Action::make('renewed')->label('Mark renewed')->icon('heroicon-o-arrow-path')->color('success')
                    ->modalHeading(fn ($record) => 'Renewed: '.$record->name)
                    ->modalDescription(fn ($record) => 'Moves the next due date to '.$record->nextAfter()->format('j M Y').'.')
                    ->schema(fn ($record) => [
                        DatePicker::make('paid_on')->label('Paid on')->default(today())->maxDate(today())->required(),
                        TextInput::make('amount')->label('Amount paid ('.$record->currency.')')->numeric()->minValue(0)->default((float) $record->amount)->required(),
                        Toggle::make('log_expense')->label('Record it as a paid expense')->default(true),
                    ])
                    ->action(function (Subscription $record, array $data) {
                        if ($data['log_expense'] ?? false) {
                            $fx = $record->currency === 'NGN' ? 1.0 : (float) (FxService::rate($record->currency, $data['paid_on']) ?? 0);
                            Expense::forceCreate([
                                'unit_id' => $record->unit_id, 'vendor_id' => $record->vendor_id,
                                'category_id' => ExpenseCategory::where('name', self::CATEGORY[$record->kind] ?? 'Hosting & software')->value('id'),
                                'description' => $record->name.' – renewal ('.(Subscription::CYCLES[$record->cycle] ?? $record->cycle).')',
                                'amount' => $data['amount'], 'currency' => $record->currency, 'fx_rate' => $fx, 'amount_ngn' => round((float) $data['amount'] * $fx, 2),
                                'date' => $data['paid_on'], 'status' => 'paid', 'requested_by_id' => auth()->id(), 'approved_by_id' => auth()->id(), 'approved_at' => now(), 'paid_at' => now(),
                            ]);
                        }
                        $record->forceFill(['next_due_on' => $record->nextAfter(), 'status' => 'active'])->save();
                        Notification::make()->title('Renewed — next due '.$record->next_due_on->format('j M Y'))->success()->send();
                    }),
                Action::make('open')->label('Edit')->icon('heroicon-o-pencil-square')->color('gray')
                    ->url(fn ($record) => \App\Filament\Resources\Subscriptions\SubscriptionResource::getUrl('edit', ['record' => $record])),
            ]);
    }
}
