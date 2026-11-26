<?php

namespace Tests\Feature;

use App\Filament\Pages\DailyUsage;
use App\Models\Carrier;
use App\Models\Invoice;
use App\Models\Playbook;
use App\Models\RouteBroadcast;
use App\Models\TrafficEntry;
use App\Services\BroadcastService;
use App\Services\CarrierBilling;
use App\Services\Ops;
use App\Services\TelecomUsage;
use Carbon\CarbonImmutable;
use Database\Seeders\CoreSeeder;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Daily usage per route type at the going rate, invoices from usage (never twice) and the Head of Telecoms Operation role. */
class TelecomUsageTest extends TestCase
{
    use RefreshDatabase;

    private Carrier $afrinet;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CoreSeeder::class, DemoSeeder::class]);
        $this->afrinet = Carrier::where('name', 'Afrinet Carrier')->firstOrFail();
        $this->afrinet->forceFill(['billing_mode' => 'postpaid'])->save();
    }

    private function log(array $attrs = []): TrafficEntry
    {
        return TrafficEntry::create(array_merge(['date' => today(), 'customer_carrier_id' => $this->afrinet->id, 'route_type' => 'cli', 'destination' => 'Ghana Mobile', 'prefix' => '233', 'minutes' => 1000], $attrs));
    }

    public function test_usage_takes_the_going_rate_and_is_priced_by_the_system(): void
    {
        $e = $this->log();
        $this->assertEqualsWithDelta(0.118, (float) $e->deck_rate, 0.000001);
        $this->assertEqualsWithDelta(0.118, (float) $e->sell_rate, 0.000001);
        $this->assertEqualsWithDelta(118.0, (float) $e->revenue, 0.001);
        $this->assertSame('USD', $e->currency);
        $this->assertSame('ok', TelecomUsage::check((float) $e->sell_rate, (float) $e->deck_rate));

        $promo = $this->log(['sell_rate' => 0.1, 'rate_note' => 'Promo agreed']);
        $this->assertSame('below', TelecomUsage::check((float) $promo->sell_rate, (float) $promo->deck_rate));
        $this->assertSame(1, app(TelecomUsage::class)->day(today()->toDateString())['flags']);

        $unknown = $this->log(['route_type' => 'tdm']);
        $this->assertNull($unknown->deck_rate);
        $this->assertEquals(0, (float) $unknown->revenue);
    }

    public function test_generate_invoices_bills_once_alerts_finance_and_locks_usage(): void
    {
        TrafficEntry::query()->delete();
        $this->log(['date' => today()->subDays(2)]);
        $this->log(['date' => today()->subDay(), 'minutes' => 500]);
        $this->log(['date' => today()->subDay(), 'route_type' => 'tdm', 'minutes' => 10, 'sell_rate' => 0.2, 'rate_note' => 'TDM test']);
        $finance = $this->makeUser('finance');
        $head = $this->makeUser('telecom_head');

        $before = Invoice::where('carrier_id', $this->afrinet->id)->count();
        $made = app(TelecomUsage::class)->generateInvoices([$this->afrinet->id], today()->subDay()->toDateString(), $head);

        $this->assertCount(1, $made);
        $inv = $made->first();
        $this->assertSame('draft', $inv->status);
        $this->assertEqualsWithDelta(118 + 59 + 2, (float) $inv->subtotal, 0.01);
        $this->assertCount(2, $inv->lines);
        $this->assertStringContainsString('CLI · Ghana Mobile', $inv->lines->firstWhere('unit_price', 0.118)->description);
        $this->assertSame(0, TrafficEntry::whereNull('invoice_id')->count());
        $this->assertSame(1, $finance->notifications()->where('data->title', 'Telecom invoices generated')->count());

        // Nothing left to bill, and the scheduled cycle close skips already-invoiced usage.
        $this->assertCount(0, app(TelecomUsage::class)->generateInvoices([$this->afrinet->id], today()->toDateString(), $head));
        $this->afrinet->forceFill(['billing_cycle' => '7/3', 'cycle_anchor' => today()->subDays(14)])->save();
        app(CarrierBilling::class)->closeCycles(CarbonImmutable::now()->addDays(7));
        $this->assertSame($before + 1, Invoice::where('carrier_id', $this->afrinet->id)->count());

        $this->expectException(\RuntimeException::class);
        TrafficEntry::first()->update(['minutes' => 1]);
    }

    public function test_daily_report_and_summary(): void
    {
        TrafficEntry::query()->delete();
        $this->log();
        $u = $this->makeUser('telecom_head');
        $svc = app(TelecomUsage::class);
        $svc->postToDailyReport($u, today()->toDateString());
        $svc->postToDailyReport($u, today()->toDateString()); // replaces, never duplicates
        $done = \App\Models\DailyReport::where('user_id', $u->id)->value('done');
        $this->assertSame(1, substr_count($done, 'Telecom usage'));
        $this->assertStringContainsString('Afrinet Carrier: CLI 1,000.00 min · USD 118.00', $done);
    }

    public function test_head_of_telecom_can_do_everything_telecom_and_self_approve_broadcasts(): void
    {
        $head = $this->makeUser('telecom_head');
        foreach (['telecom.buy_rates', 'telecom.margins', 'telecom.billing', 'telecom.prepaid', 'telecom.routes', 'telecom.broadcasts'] as $m) {
            $this->assertTrue($head->canDo($m, 'approve') || $head->canDo($m, 'edit'), $m);
        }
        $this->assertTrue($head->canDo('finance.invoices', 'create'));
        $this->assertTrue($head->canDo('attendance', 'create')); // clocks himself in, nothing more
        $this->assertTrue($head->canDo('reports.daily', 'create'));
        $this->assertSame('Head of Telecoms Operation', $head->role->name);
        $this->assertSame('own', \App\Authz\Access::scope($head, 'hr.queries', 'edit')); // answers queries sent to him; HR decides outcomes
        $this->assertFalse($head->canDo('hr.salaries', 'view'));
        // A staff member heading the unit, not an admin: no deductions, policies, attendance edits, leave approval or settings.
        foreach ([['hr.deductions', 'view'], ['hr.deductions', 'create'], ['attendance', 'view'], ['attendance.review', 'approve'], ['leave', 'approve'], ['settings', 'view'], ['hr.staff', 'view'], ['finance.bank', 'view']] as [$m, $a]) {
            $this->assertFalse($head->canDo($m, $a), "$m:$a");
        }
        $this->actingAs($head);
        $this->assertFalse(\App\Filament\Resources\AttendanceDays\AttendanceDayResource::canCreate());
        $this->assertFalse(\App\Filament\Resources\ExpenseCategories\ExpenseCategoryResource::canCreate());
        $this->assertFalse(\App\Filament\Resources\LatenessPolicies\LatenessPolicyResource::canCreate());
        $this->assertFalse(\App\Filament\Widgets\AiTeamActivity::seesActivity());
        $ops = $this->makeUser('telecom_ops');
        $this->assertFalse($ops->canDo('telecom.buy_rates', 'view'));

        $b = RouteBroadcast::forceCreate(['subject' => 'Today\'s CLI routes', 'body' => 'Fresh CLI routes', 'recipient_carrier_ids' => [], 'status' => 'draft', 'created_by_id' => $head->id]);
        app(BroadcastService::class)->approve($b, $head);
        $this->assertSame('approved', $b->fresh()->status);

        $this->actingAs($head)->get(DailyUsage::getUrl())->assertOk()->assertSee('Waiting to be invoiced');
    }

    public function test_telecom_playbooks_follow_the_role(): void
    {
        $this->assertGreaterThanOrEqual(10, Playbook::where('assign_role', 'telecom_head')->count());
        $head = $this->makeUser('telecom_head');
        $monday = CarbonImmutable::parse('next monday', 'Africa/Lagos');
        app(Ops::class)->generatePlaybookTasks($monday);
        $titles = \App\Models\Task::where('assignee_id', $head->id)->pluck('title');
        $this->assertContains('Log today\'s usage (TDM, CLI, CC)', $titles);
        $this->assertContains('Generate & send invoices', $titles);
    }

    public function test_unit_head_queries_own_team_only_and_hr_decides(): void
    {
        $head = $this->makeUser('telecom_head');
        $teammate = $this->makeUser('telecom_ops');
        $outsider = $this->makeUser('staff', ['primary_unit_id' => \App\Models\BusinessUnit::where('code', 'ACADEMY')->value('id')]);
        $hr = $this->makeUser('hr');

        $this->actingAs($head);
        $allowed = \App\Filament\Resources\StaffQueries\StaffQueryResource::queryableStaff();
        $this->assertArrayHasKey($teammate->id, $allowed);
        $this->assertArrayNotHasKey($outsider->id, $allowed);
        $this->assertArrayNotHasKey($head->id, $allowed);
        $this->assertTrue(\App\Filament\Resources\StaffQueries\StaffQueryResource::canCreate());
        $this->assertFalse(\App\Filament\Resources\StaffQueries\StaffQueryResource::hrDecides());

        \Livewire\Livewire::test(\App\Filament\Resources\StaffQueries\Pages\ManageStaffQueries::class)
            ->callAction('create', ['user_id' => $teammate->id, 'subject' => 'Missing usage for 24 Nov', 'details' => 'Please explain.', 'respond_by' => today()->addDays(2)->toDateString()])
            ->assertHasNoActionErrors();
        $q = \App\Models\StaffQuery::firstOrFail();
        $this->assertSame($head->id, $q->issued_by_id);
        $this->assertSame(1, $teammate->notifications()->count());
        $this->assertSame(1, $hr->notifications()->where('data->title', 'Staff query raised')->count());

        $this->assertTrue($teammate->canDo('hr.queries', 'edit'));
        $this->actingAs($hr);
        $this->assertTrue(\App\Filament\Resources\StaffQueries\StaffQueryResource::hrDecides());
    }
}
