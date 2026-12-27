<?php

namespace Tests\Feature;

use App\Filament\Pages\Scoreboard;
use App\Filament\Resources\Contacts\Pages\EditContact;
use App\Filament\Resources\Subscriptions\SubscriptionResource;
use App\Filament\Resources\Targets\Pages\ManageTargets;
use App\Models\Activity;
use App\Models\BusinessUnit;
use App\Models\Contact;
use App\Models\Subscription;
use App\Models\Target;
use App\Models\Ticket;
use App\Models\User;
use App\Services\TargetProgress;
use Database\Seeders\CoreSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class ScoreboardTest extends TestCase
{
    use RefreshDatabase;

    private User $hire;

    private string $web;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CoreSeeder::class);
        $this->travelTo('2027-01-13 11:00:00'); // a Wednesday
        $this->web = BusinessUnit::where('code', 'FIGUREWEB')->value('id');
        $this->hire = $this->makeUser('customer_success', ['primary_unit_id' => $this->web]);
    }

    private function contact(?string $unit = null): Contact
    {
        return Contact::create(['primary_unit_id' => $unit ?? $this->web, 'display_name' => 'Client '.uniqid(), 'lifecycle' => 'customer']);
    }

    private function sub(array $a = []): Subscription
    {
        return Subscription::create($a + ['side' => 'customer', 'unit_id' => $this->web, 'name' => 'client.ng', 'kind' => 'domain', 'amount' => 15000, 'cycle' => 'annually', 'next_due_on' => '2027-01-15', 'status' => 'active']);
    }

    private function target(string $metric, float $goal = 3, ?User $u = null): Target
    {
        return Target::create(['user_id' => ($u ?? $this->hire)->id, 'week_start' => '2027-01-13', 'metric' => $metric, 'target' => $goal]);
    }

    private function score(Target $t): float
    {
        app(TargetProgress::class)->refresh(now(), now());

        return (float) $t->fresh()->achieved;
    }

    public function test_new_role_logs_whatsapp_and_each_customer_counts_once(): void
    {
        $t = $this->target('customers_contacted');
        $this->assertSame('2027-01-11', $t->fresh()->week_start->toDateString());
        $c = $this->contact();
        $this->actingAs($this->hire);
        foreach (['whatsapp', 'call', 'note'] as $type) {
            Livewire::test(EditContact::class, ['record' => $c->id])->callAction('log', ['type' => $type, 'occurred_at' => now()->toDateTimeString(), 'summary' => 'Renewal reminder'])->assertHasNoActionErrors();
        }
        $this->assertSame(3, Activity::where('contact_id', $c->id)->count());
        $this->assertSame(1.0, $this->score($t));
        Activity::create(['contact_id' => $this->contact()->id, 'actor_id' => $this->hire->id, 'type' => 'call', 'summary' => 'Last week', 'occurred_at' => '2027-01-10 23:59:00']);
        $this->assertSame(1.0, $this->score($t));
        Activity::create(['contact_id' => $this->contact()->id, 'actor_id' => $this->hire->id, 'type' => 'call', 'summary' => 'Sunday night', 'occurred_at' => '2027-01-17 23:30:00']);
        $this->assertSame(2.0, $this->score($t));
    }

    public function test_closed_complaints_count_and_reopened_ones_do_not(): void
    {
        $t = $this->target('tickets_resolved');
        $k = Ticket::create(['unit_id' => $this->web, 'number' => 'T-1', 'subject' => 'Site down', 'status' => 'open', 'assignee_id' => $this->hire->id]);
        $k->update(['status' => 'resolved']);
        $this->assertNotNull($k->fresh()->resolved_at);
        $this->assertSame(1.0, $this->score($t));
        $k->update(['status' => 'open']);
        $this->assertNull($k->fresh()->resolved_at);
        $this->assertSame(0.0, $this->score($t));
    }

    public function test_renewals_are_credited_to_whoever_followed_up(): void
    {
        $t = $this->target('renewals_saved');
        $c = $this->contact();
        $s = $this->sub(['contact_id' => $c->id]);
        Activity::create(['contact_id' => $c->id, 'actor_id' => $this->hire->id, 'type' => 'call', 'summary' => 'Called', 'occurred_at' => now()->subDays(5)]);
        $s->update(['next_due_on' => '2027-01-20']); // a small date correction is not a renewal
        $this->assertSame(0.0, $this->score($t));
        $s->update(['next_due_on' => '2028-01-15']);
        $this->assertSame(1.0, $this->score($t));

        $this->sub(['contact_id' => $this->contact()->id])->update(['next_due_on' => '2028-01-15']); // nobody followed up
        $this->sub(['side' => 'own'])->update(['next_due_on' => '2028-01-15']); // our own cost
        $this->assertSame(1.0, $this->score($t));
        $this->assertSame(2, Activity::where('type', 'renewal')->count());
    }

    public function test_videos_need_a_link_and_count_once(): void
    {
        $t = $this->target('videos_posted');
        $this->actingAs($this->hire);
        Livewire::test(Scoreboard::class)->callAction('video', ['title' => 'Tip', 'url' => 'not a link'])->assertHasActionErrors(['url']);
        Livewire::test(Scoreboard::class)->callAction('video', ['title' => 'Tip', 'url' => 'https://instagram.com/reel/1/'])->assertHasNoActionErrors();
        Livewire::test(Scoreboard::class)->callAction('video', ['title' => 'Tip', 'url' => 'https://instagram.com/reel/1']);
        $this->assertSame(1.0, $this->score($t));
    }

    public function test_everyone_sees_the_scoreboard_but_only_managers_change_targets(): void
    {
        $this->target('customers_contacted', 30);
        $other = $this->makeUser('telecom_head');
        $this->actingAs($other)->get(Scoreboard::getUrl())->assertOk()->assertSee($this->hire->name)->assertSee('Customers contacted');
        $this->assertFalse($other->canDo('targets', 'edit'));
        $this->assertFalse($this->hire->canDo('targets', 'edit'));
        $this->flushSession(); // a new browser, not a user switch in the same one
        $this->actingAs($this->makeUser('auditor'))->get(Scoreboard::getUrl())->assertForbidden();
    }

    public function test_custom_targets_keep_the_typed_number(): void
    {
        $this->actingAs($this->makeUser('super_admin'));
        Livewire::test(ManageTargets::class)->callAction('create', ['user_id' => $this->hire->id, 'week_start' => '2027-01-13', 'metric' => 'custom', 'label' => 'Flyers', 'target' => 10, 'achieved' => 4])->assertHasNoActionErrors();
        Livewire::test(ManageTargets::class)->callAction('create', ['user_id' => $this->hire->id, 'week_start' => '2027-01-13', 'metric' => 'videos_posted', 'target' => 3])->assertHasNoActionErrors();
        $this->assertSame(4.0, $this->score(Target::where('metric', 'custom')->first()));
        $this->assertSame(0.0, (float) Target::where('metric', 'videos_posted')->first()->achieved);
    }

    public function test_new_role_sees_customer_renewals_but_not_company_costs_or_money(): void
    {
        $mine = $this->sub(['name' => 'customer-domain.ng']);
        $cost = $this->sub(['side' => 'own', 'name' => 'Our secret server']);
        $telecom = BusinessUnit::where('code', 'TELECOM')->value('id');
        $this->actingAs($this->hire);
        $this->get(SubscriptionResource::getUrl())->assertOk()->assertSee($mine->name)->assertDontSee($cost->name);
        $this->assertFalse(SubscriptionResource::canView($cost));
        $this->assertFalse(SubscriptionResource::canEdit($mine));
        $this->get(EditContact::getUrl(['record' => $this->contact($telecom)->id]))->assertNotFound();
        foreach (['hr.salaries', 'payroll', 'finance.income', 'finance.debts', 'dashboard.finance', 'settings'] as $m) {
            $this->assertFalse($this->hire->canDo($m), $m);
        }
        $this->hire->units()->attach($telecom); // adding the Telecom unit opens its customers for tracking
        $this->actingAs($this->hire->fresh())->get(EditContact::getUrl(['record' => $this->contact($telecom)->id]))->assertOk();
        $this->flushSession();
        $this->actingAs($this->makeUser('finance'))->get(SubscriptionResource::getUrl())->assertSee($cost->name);
    }
}
