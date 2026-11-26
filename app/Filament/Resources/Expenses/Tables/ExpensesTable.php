<?php

namespace App\Filament\Resources\Expenses\Tables;

use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class ExpensesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('date', 'desc')
            ->columns([
                TextColumn::make('date')->label('Date')->date('j M Y')->sortable(),
                TextColumn::make('unit.name')
                    ->searchable(),
                TextColumn::make('category.name')
                    ->searchable(),
                TextColumn::make('vendor.name')
                    ->searchable(),
                TextColumn::make('description')
                    ->searchable(),
                TextColumn::make('amount')
                    ->numeric()
                    ->sortable()
                    ->summarize(\Filament\Tables\Columns\Summarizers\Sum::make()->label('Total')),
                TextColumn::make('currency')
                    ->searchable(),
                TextColumn::make('fx_rate')
                    ->numeric()
                    ->sortable(),
                TextColumn::make('amount_ngn')
                    ->numeric()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('vat')
                    ->numeric()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('wht')
                    ->numeric()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('due_date')
                    ->date()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('status')->badge()
                    ->color(fn ($state) => match ($state) { 'requested' => 'warning', 'approved' => 'info', 'paid' => 'success', 'rejected' => 'danger', default => 'gray' })
                    ->searchable(),
                TextColumn::make('receiptFile.id')
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('requestedBy.name')
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('approvedBy.name')
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('approved_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('paid_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('updated_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                \Filament\Tables\Filters\Filter::make('period')->label('Date range')
                    ->schema([\Filament\Forms\Components\DatePicker::make('from'), \Filament\Forms\Components\DatePicker::make('until')])
                    ->query(fn (\Illuminate\Database\Eloquent\Builder $query, array $data) => $query
                        ->when($data['from'] ?? null, fn ($q, $v) => $q->whereDate('date', '>=', $v))
                        ->when($data['until'] ?? null, fn ($q, $v) => $q->whereDate('date', '<=', $v)))
                    ->indicateUsing(fn (array $data) => array_filter([
                        ($data['from'] ?? null) ? 'From '.\Carbon\Carbon::parse($data['from'])->format('j M Y') : null,
                        ($data['until'] ?? null) ? 'Until '.\Carbon\Carbon::parse($data['until'])->format('j M Y') : null,
                    ])),
                \Filament\Tables\Filters\SelectFilter::make('month')->label('Month')
                    ->options(fn () => collect(range(0, 17))->mapWithKeys(fn ($i) => [now()->startOfMonth()->subMonths($i)->format('Y-m') => now()->startOfMonth()->subMonths($i)->format('F Y')])->all())
                    ->query(fn (\Illuminate\Database\Eloquent\Builder $query, array $data) => $query->when($data['value'] ?? null, fn ($q, $v) => $q->whereYear('date', substr($v, 0, 4))->whereMonth('date', substr($v, 5, 2)))),
                \Filament\Tables\Filters\SelectFilter::make('status')->options(['requested' => 'Waiting for approval', 'approved' => 'Approved', 'paid' => 'Paid', 'rejected' => 'Rejected']),
                \Filament\Tables\Filters\SelectFilter::make('category_id')->label('Category')->relationship('category', 'name'),
            ])
            ->recordActions([
                \Filament\Actions\Action::make('approve')->label('Approve')->icon('heroicon-o-check')->color('success')->requiresConfirmation()
                    ->visible(fn ($record) => $record->status === 'requested' && auth()->user()->canDo('finance.expenses', 'approve'))
                    ->action(function ($record) {
                        $why = static::approve($record);
                        $why === null
                            ? \Filament\Notifications\Notification::make()->title('Expense approved')->success()->send()
                            : \Filament\Notifications\Notification::make()->title($why)->warning()->send();
                    }),
                \Filament\Actions\Action::make('reject')->label('Reject')->color('danger')->requiresConfirmation()
                    ->visible(fn ($record) => $record->status === 'requested' && auth()->user()->canDo('finance.expenses', 'approve'))
                    ->action(fn ($record) => $record->forceFill(['status' => 'rejected', 'approved_by_id' => auth()->id(), 'approved_at' => now()])->save()),
                \Filament\Actions\Action::make('paid')->label('Mark paid')->color('gray')
                    ->visible(fn ($record) => $record->status === 'approved' && auth()->user()->canDo('finance.expenses', 'edit'))
                    ->action(fn ($record) => $record->forceFill(['status' => 'paid', 'paid_at' => now()])->save()),
                EditAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    \Filament\Actions\BulkAction::make('approveSelected')->label('Approve selected')->icon('heroicon-o-check')->color('success')
                        ->visible(fn () => auth()->user()->canDo('finance.expenses', 'approve'))
                        ->requiresConfirmation()->modalDescription('Approves every selected expense that is still waiting. The same rules apply as approving one by one.')
                        ->deselectRecordsAfterCompletion()
                        ->action(function (\Illuminate\Support\Collection $records) {
                            $done = 0; $skipped = [];
                            foreach ($records->where('status', 'requested') as $r) {
                                ($why = static::approve($r)) === null ? $done++ : $skipped[$why] = ($skipped[$why] ?? 0) + 1;
                            }
                            $n = \Filament\Notifications\Notification::make()->title($done.' expense(s) approved')->success();
                            if ($skipped) {
                                $n->body('Not approved: '.collect($skipped)->map(fn ($c, $why) => $c.' × '.$why)->implode('; '))->warning();
                            }
                            $n->send();
                        }),
                    DeleteBulkAction::make(),
                ]),
            ]);
    }

    /**
     * Approve one expense. Returns null when approved, otherwise the reason it was not.
     * Nobody approves their own request, except the Super Admin (recorded as approved by them in the audit log).
     */
    public static function approve(\App\Models\Expense $record): ?string
    {
        $u = auth()->user();
        if ($record->status !== 'requested') {
            return 'already decided';
        }
        if ($record->requested_by_id === $u->id && ! $u->isRole('super_admin')) {
            return 'your own request (another approver needed)';
        }
        $limit = (float) \App\Models\Setting::get('finance.approval_limit_ngn', 500000);
        if ((float) $record->amount_ngn > $limit && ! $u->isRole('super_admin', 'admin')) {
            return 'above the ₦'.number_format($limit).' limit (needs Admin or Super Admin)';
        }
        $record->forceFill(['status' => 'approved', 'approved_by_id' => $u->id, 'approved_at' => now()])->save();
        if ($record->requested_by_id !== $u->id) {
            \App\Models\User::find($record->requested_by_id)?->notify(new \App\Notifications\Alert('Expense approved', $record->description));
        }

        return null;
    }
}
