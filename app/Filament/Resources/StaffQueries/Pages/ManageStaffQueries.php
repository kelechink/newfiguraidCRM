<?php

namespace App\Filament\Resources\StaffQueries\Pages;

use App\Filament\Resources\StaffQueries\StaffQueryResource;
use App\Models\User;
use App\Services\Ops;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageStaffQueries extends ManageRecords
{
    protected static string $resource = StaffQueryResource::class;

    public function getSubheading(): ?string
    {
        return 'Queries you raised or received. Unit heads may query their own team; HR decides every outcome.';
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('Query a staff member')->modalHeading('Query a staff member')
                ->mutateDataUsing(function (array $data): array {
                    abort_unless(array_key_exists($data['user_id'], StaffQueryResource::queryableStaff()), 403);
                    $staff = User::find($data['user_id']);

                    return $data + ['issued_by_id' => auth()->id(), 'unit_id' => $staff->primary_unit_id ?? auth()->user()->primary_unit_id, 'status' => 'open'];
                })
                ->after(function ($record) {
                    $record->user->notify(new \App\Notifications\Alert('You have a query', $record->subject.' — please respond by '.$record->respond_by->format('j M'), '/app/staff-queries', true));
                    Ops::notifyRoles(['hr'], 'Staff query raised', auth()->user()->name.' queried '.$record->user->name.': '.$record->subject, '/app/staff-queries');
                }),
        ];
    }
}
