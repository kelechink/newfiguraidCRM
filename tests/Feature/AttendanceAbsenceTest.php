<?php

namespace Tests\Feature;

use App\Models\AttendanceDay;
use App\Models\Deduction;
use App\Models\PublicHoliday;
use App\Services\AttendanceService;
use Carbon\CarbonImmutable;
use Database\Seeders\CoreSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** No clock-in on a working day = absent; weekends and listed public holidays are not; the Super Admin is exempt. */
class AttendanceAbsenceTest extends TestCase
{
    use RefreshDatabase;

    public function test_absence_rules_and_super_admin_exemption(): void
    {
        $this->seed(CoreSeeder::class);
        $svc = app(AttendanceService::class);
        $staff = $this->makeUser('staff');
        $boss = $this->makeUser('super_admin');
        foreach ([$staff, $boss] as $u) {
            $u->staffProfile()->updateOrCreate([], ['start_date' => '2026-01-01', 'employee_no' => 'T-'.substr($u->id, -6), 'job_title' => 'Staff', 'working_days' => [1, 2, 3, 4, 5]]);
        }

        $monday = CarbonImmutable::parse('last monday', 'Africa/Lagos')->subWeek();
        $sunday = $monday->subDay();
        $holiday = $monday->addDay();
        PublicHoliday::forceCreate(['date' => $holiday->toDateString(), 'name' => 'Test holiday']);

        $this->assertSame('absent', $svc->recompute($staff, $monday->toDateString())->status);
        $this->assertSame('weekend', $svc->recompute($staff, $sunday->toDateString())->status);
        $this->assertSame('holiday', $svc->recompute($staff, $holiday->toDateString())->status);

        $this->assertSame('exempt', $svc->recompute($boss, $monday->toDateString())->status);
        $this->assertTrue($boss->attendanceExempt());
        $svc->deductionsForMonth($boss, $monday->format('Y-m'));
        $this->assertSame(0, Deduction::where('user_id', $boss->id)->count());
        $this->assertSame(0, AttendanceDay::where('user_id', $boss->id)->where('status', 'absent')->count());

        $this->actingAs($boss);
        $this->assertFalse(\App\Filament\Widgets\ClockCard::canView());
    }
}
