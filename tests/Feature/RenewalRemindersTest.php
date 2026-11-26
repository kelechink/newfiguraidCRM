<?php

namespace Tests\Feature;

use App\Filament\Widgets\UpcomingRenewals;
use App\Models\BusinessUnit;
use App\Models\Expense;
use App\Models\Subscription;
use App\Services\Ops;
use Database\Seeders\CoreSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** Our recurring costs: staged reminders to Super Admin / admin / Finance, dashboard list and "Mark renewed". */
class RenewalRemindersTest extends TestCase
{
    use RefreshDatabase;

    private function sub(string $name, int $inDays, string $side = 'vendor'): Subscription
    {
        return Subscription::forceCreate(['side' => $side, 'unit_id' => BusinessUnit::value('id'), 'name' => $name, 'kind' => 'hosting', 'amount' => 19999.5, 'currency' => 'NGN', 'cycle' => 'monthly', 'next_due_on' => today()->addDays($inDays), 'status' => 'active']);
    }

    public function test_reminders_dashboard_and_mark_renewed(): void
    {
        $this->seed(CoreSeeder::class);
        $boss = $this->makeUser('super_admin');
        $staff = $this->makeUser('staff');
        $ruach = $this->sub('Ruach Hosting – VoIP VM', 7);
        $this->sub('Contabo VPS', -3);
        $this->sub('Not yet', 20);
        $this->sub('Client hosting we bill', 7, 'customer');

        $ops = app(Ops::class);
        $ops->renewals();
        $titles = $boss->notifications()->pluck('data')->map(fn ($d) => $d['title'].': '.$d['body']);
        $this->assertTrue($titles->contains(fn ($t) => str_contains($t, 'Renewal coming up: Ruach Hosting')));
        $this->assertTrue($titles->contains(fn ($t) => str_contains($t, 'Renewal overdue: Contabo VPS')));
        $this->assertFalse($titles->contains(fn ($t) => str_contains($t, 'Not yet') || str_contains($t, 'Client hosting')));
        $this->assertSame(0, $staff->notifications()->count());

        $ops->renewals(); // same day: no repeats
        $this->assertSame($titles->count(), $boss->fresh()->notifications()->count());

        $this->actingAs($boss);
        $this->assertTrue(UpcomingRenewals::canView());
        Livewire::test(UpcomingRenewals::class)
            ->assertCanSeeTableRecords([$ruach])
            ->callTableAction('renewed', $ruach, ['paid_on' => today()->toDateString(), 'amount' => 19999.5, 'log_expense' => true])
            ->assertHasNoTableActionErrors();
        $this->assertSame(today()->addDays(7)->addMonthNoOverflow()->toDateString(), $ruach->fresh()->next_due_on->toDateString());
        $e = Expense::firstOrFail();
        $this->assertSame('paid', $e->status);
        $this->assertEquals(19999.5, (float) $e->amount_ngn);

        $this->actingAs($staff);
        $this->assertFalse(UpcomingRenewals::canView());
    }
}
