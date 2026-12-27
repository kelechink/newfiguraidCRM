<?php

namespace App\Services;

use App\Models\Activity;
use App\Models\Deal;
use App\Models\Subscription;
use App\Models\Target;
use App\Models\Task;
use App\Models\Ticket;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/** Counts staff targets from recorded work, so nobody types their own score. */
class TargetProgress
{
    public const METRICS = [
        'customers_contacted' => 'Customers contacted',
        'tickets_resolved' => 'Complaints closed',
        'renewals_saved' => 'Renewals saved',
        'videos_posted' => 'Videos posted',
        'deals_won' => 'Sales won',
        'tasks_done' => 'Tasks completed',
        'custom' => 'Custom (typed by hand)',
    ];

    /** Logged conversations that count as contacting a customer. Notes do not. */
    public const CONTACT_TYPES = ['call', 'whatsapp', 'teams_log', 'meeting'];

    /** A renewal is credited to the last person who logged a conversation with the customer in this many days. */
    public const CREDIT_DAYS = 30;

    public static function isAutomatic(?string $metric): bool
    {
        return $metric !== null && $metric !== 'custom' && (isset(self::METRICS[$metric]) || $metric === 'leads_contacted');
    }

    public function count(string $metric, string $userId, CarbonInterface $from, CarbonInterface $to): int
    {
        $range = [$from, $to];

        return match ($metric) {
            // Each customer counts once a week, however many times they were called
            'customers_contacted', 'leads_contacted' => Activity::where('actor_id', $userId)->whereIn('type', self::CONTACT_TYPES)->whereNotNull('contact_id')->whereBetween('occurred_at', $range)->distinct()->count('contact_id'),
            'tickets_resolved' => Ticket::where('assignee_id', $userId)->whereIn('status', Ticket::CLOSED)->whereBetween('resolved_at', $range)->count(),
            'renewals_saved' => Activity::where('actor_id', $userId)->where('type', 'renewal')->whereBetween('occurred_at', $range)->count(),
            'videos_posted' => Activity::where('actor_id', $userId)->where('type', 'video')->whereBetween('occurred_at', $range)->count(),
            'deals_won' => Deal::where('owner_id', $userId)->where('status', 'won')->whereBetween('won_at', $range)->count(),
            'tasks_done' => Task::where('assignee_id', $userId)->whereBetween('completed_at', $range)->count(),
            default => 0,
        };
    }

    /** Recount every automatic target whose week starts between the two dates' weeks. */
    public function refresh(CarbonInterface $from, CarbonInterface $to): int
    {
        $n = 0;
        $weeks = [CarbonImmutable::instance($from)->startOfWeek(CarbonInterface::MONDAY)->toDateString(), $to->toDateString()];
        foreach (Target::whereBetween('week_start', $weeks)->get() as $t) {
            if (! self::isAutomatic($t->metric)) {
                continue;
            }
            $start = CarbonImmutable::parse($t->week_start->toDateString());
            $count = $this->count($t->metric, $t->user_id, $start, $start->addDays(6)->endOfDay());
            if ((float) $t->achieved !== (float) $count) {
                $t->achieved = $count;
                $t->saveQuietly(); // routine counting, not a decision: keep it out of the audit trail
                $n++;
            }
        }

        return $n;
    }

    /** Only a real renewal counts: the date moves on by about a month or more, to a date still ahead. */
    public function recordRenewal(Subscription $s, mixed $was): void
    {
        if (! $was || ! $s->next_due_on || ! $s->next_due_on->isAfter(today()) || CarbonImmutable::parse($was)->diffInDays($s->next_due_on, false) < 25) {
            return;
        }
        $staff = $s->contact_id ? Activity::where('contact_id', $s->contact_id)->whereNotNull('actor_id')->whereIn('type', self::CONTACT_TYPES)
            ->whereBetween('occurred_at', [now()->subDays(self::CREDIT_DAYS), now()])->latest('occurred_at')->value('actor_id') : null;
        Activity::create(['contact_id' => $s->contact_id, 'actor_id' => $staff, 'type' => 'renewal', 'summary' => "Renewed: $s->name, now due ".$s->next_due_on->format('j M Y'), 'data' => ['subscription_id' => $s->id], 'occurred_at' => now()]);
    }

    /** The link is the proof, and one video counts once. Returns false when it is already recorded. */
    public function recordVideo(string $userId, string $url, string $title): bool
    {
        $url = rtrim(trim($url), '/');
        if (Activity::where('type', 'video')->where('data->url', $url)->exists()) {
            return false;
        }
        Activity::create(['actor_id' => $userId, 'type' => 'video', 'summary' => $title, 'data' => ['url' => $url], 'occurred_at' => now()]);

        return true;
    }
}
