<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use App\Models\Concerns\Audited;

class Subscription extends Model
{
    use HasUlids, Audited;

    protected $guarded = ['id'];

    /** A customer service whose due date moves forward by a cycle has been renewed: log it, credited to whoever followed up. */
    protected static function booted(): void
    {
        static::updated(function (self $s) {
            if ($s->side === 'customer' && $s->status === 'active' && $s->wasChanged('next_due_on')) {
                app(\App\Services\TargetProgress::class)->recordRenewal($s, $s->getOriginal('next_due_on'));
            }
        });
    }

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'next_due_on' => 'date',
            'auto_renew' => 'boolean',
            'reminders_sent' => 'array',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    /** Sides that are Figuraid's own costs (we pay the vendor). 'customer' = a service we bill a client for. */
    public const OUR_COSTS = ['own', 'vendor'];

    public const CYCLES = ['monthly' => 'Monthly', 'quarterly' => 'Quarterly', 'biannually' => 'Every 6 months', 'annually' => 'Yearly', 'biennially' => 'Every 2 years'];

    public const KINDS = ['hosting' => 'Hosting / server', 'domain' => 'Domain', 'software' => 'Software / tool', 'licence' => 'Licence', 'telecom' => 'Telecom / internet', 'rent' => 'Rent & utilities', 'other' => 'Other'];

    /** The next due date after this one, by billing cycle. */
    public function nextAfter(?\Carbon\CarbonInterface $from = null): \Carbon\CarbonInterface
    {
        $d = ($from ?? $this->next_due_on)->copy();

        return match ($this->cycle) {
            'quarterly' => $d->addMonthsNoOverflow(3),
            'biannually' => $d->addMonthsNoOverflow(6),
            'annually', 'yearly' => $d->addYearNoOverflow(),
            'biennially' => $d->addYearsNoOverflow(2),
            default => $d->addMonthNoOverflow(),
        };
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'contact_id');
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(BusinessUnit::class, 'unit_id');
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class, 'vendor_id');
    }
}
