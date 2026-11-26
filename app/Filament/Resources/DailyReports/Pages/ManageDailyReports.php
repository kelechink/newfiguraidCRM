<?php

namespace App\Filament\Resources\DailyReports\Pages;

use App\Filament\Resources\DailyReports\DailyReportResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageDailyReports extends ManageRecords
{
    protected static string $resource = DailyReportResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->mutateDataUsing(fn (array $data): array => \App\Authz\Access::scope(auth()->user(), 'reports.daily', 'create') === 'all' ? $data : ['user_id' => auth()->id()] + $data),
        ];
    }
}
