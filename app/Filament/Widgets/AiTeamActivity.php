<?php

namespace App\Filament\Widgets;

use App\Models\AiAgent;
use Filament\Tables\Columns\ColorColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;

/**
 * The AI team on the staff dashboard. Everyone sees who is on the team and what each one does;
 * only the main admins see what each agent did last (it can name private messages to other people).
 */
class AiTeamActivity extends TableWidget
{
    protected static ?int $sort = 4;

    protected int|string|array $columnSpan = 'full';

    protected ?string $pollingInterval = '30s';

    /** What each AI colleague does, in plain words for staff (their internal instructions stay private). */
    public const FUNCTIONS = [
        'front_desk' => 'Answers website, WhatsApp and email enquiries, takes details and hands over to the right team.',
        'analyst' => 'Writes the morning brief from the numbers and suggests the most valuable follow-ups.',
        'support' => 'FigureWeb hosting, domain and email support; opens a ticket when an engineer is needed.',
        'vendor' => 'Chases suppliers for quotes and delivery updates and summarises what changed.',
        'social' => 'Drafts social media posts in the brand voice for approval.',
        'care' => 'Birthday wishes, renewal reminders, win-back notes and satisfaction surveys.',
        'hr' => 'Day-to-day HR help: attendance, leave, onboarding, training and staff points.',
        'accountant' => 'Keeps the books tidy: expenses, receipts, bank matching, bills and month-end.',
        'gm' => 'Keeps work moving: overdue tasks, stalled deals, response times and the weekly review.',
        'email' => 'Drafts email campaigns for approval.',
    ];

    public static function seesActivity(): bool
    {
        return (bool) auth()->user()?->isRole('super_admin', 'admin');
    }

    public function table(Table $table): Table
    {
        $admin = static::seesActivity();

        return $table->heading('AI team')
            ->description($admin ? null : 'Your AI colleagues and what each one does. Ask Ada in Team chat to reach any of them.')
            ->query(AiAgent::query()->orderBy('name'))->paginated(false)->columns([
                ColorColumn::make('color')->label(''),
                TextColumn::make('name')->weight('bold')->description(fn ($record) => $record->role),
                TextColumn::make('function')->label('What they do')->state(fn ($record) => self::FUNCTIONS[$record->key] ?? $record->role)->wrap()->limit(160)->visible(! $admin),
                TextColumn::make('status')->badge()->color(fn ($state) => $state === 'active' ? 'success' : 'gray'),
                TextColumn::make('last_action')->label('Latest')->limit(80)->placeholder('Idle')->visible($admin),
                TextColumn::make('last_active_at')->since()->label('When')->visible($admin),
            ]);
    }
}
