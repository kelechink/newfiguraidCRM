<?php

namespace App\Filament\Pages;

use App\Models\Activity;
use App\Models\Target;
use App\Services\TargetProgress;
use BackedEnum;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;

/** Everyone's weekly targets, visible to all active staff. Work counts only: no salaries or company money. */
class Scoreboard extends Page
{
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-chart-bar';

    protected static string|\UnitEnum|null $navigationGroup = 'Today';

    protected static ?int $navigationSort = 4;

    protected static ?string $slug = 'scoreboard';

    protected static ?string $title = 'Team scoreboard';

    protected string $view = 'filament.pages.scoreboard';

    public string $week = '';

    public static function canAccess(): bool
    {
        $u = auth()->user();

        return $u?->status === 'active' && $u->canDo('dashboard.today');
    }

    public function mount(): void
    {
        $this->week = now()->startOfWeek(CarbonInterface::MONDAY)->toDateString();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('video')->label('Record a video')->icon('heroicon-o-video-camera')
                ->modalDescription('Paste the link after the video is live. Each video counts once, even if it is on several accounts.')
                ->schema([
                    TextInput::make('title')->label('What is it about?')->required()->maxLength(200),
                    TextInput::make('url')->label('Link to the video')->url()->required()->maxLength(500),
                ])
                ->action(function (array $data) {
                    app(TargetProgress::class)->recordVideo(auth()->id(), $data['url'], $data['title'])
                        ? Notification::make()->title('Video recorded')->success()->send()
                        : Notification::make()->title('That video is already recorded')->warning()->send();
                }),
        ];
    }

    protected function getViewData(): array
    {
        $current = CarbonImmutable::now()->startOfWeek(CarbonInterface::MONDAY);
        $weeks = collect(range(0, 7))->mapWithKeys(fn ($i) => [$current->subWeeks($i)->toDateString() => $i === 0 ? 'This week' : 'Week of '.$current->subWeeks($i)->format('j M Y')]);
        $week = CarbonImmutable::parse($weeks->has($this->week) ? $this->week : $current->toDateString());
        app(TargetProgress::class)->refresh($week, $week);

        return [
            'weeks' => $weeks,
            'people' => Target::whereDate('week_start', $week->toDateString())->whereHas('user', fn ($q) => $q->where('status', 'active'))->with('user')->orderBy('metric')->get()->groupBy('user_id')->sortBy(fn ($t) => $t->first()->user->name),
            'videos' => Activity::where('type', 'video')->whereBetween('occurred_at', [$week, $week->addDays(6)->endOfDay()])->with('actor')->latest('occurred_at')->get(),
        ];
    }
}
