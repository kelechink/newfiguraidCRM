<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use App\Models\Concerns\Audited;

class TrafficEntry extends Model
{
    use HasUlids, Audited;

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        // Going rate, default charged rate, revenue and cost are always worked out by the system.
        static::saving(fn (TrafficEntry $e) => \App\Services\TelecomUsage::price($e));
    }

    protected function casts(): array
    {
        return [
            'date' => 'date',
            'minutes' => 'decimal:4',
            'sell_rate' => 'decimal:6',
            'buy_rate' => 'decimal:6',
            'revenue' => 'decimal:4',
            'cost' => 'decimal:4',
            'deck_rate' => 'decimal:6',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    /** Units may be typed as decimal minutes or as the switch shows them: "3022:56" (min:sec) or "50:22:56" (h:min:sec). */
    protected function minutes(): \Illuminate\Database\Eloquent\Casts\Attribute
    {
        return \Illuminate\Database\Eloquent\Casts\Attribute::make(set: fn ($v) => \App\Services\TelecomUsage::parseDuration($v));
    }

    /** Duration as the switch shows it, e.g. 3022:56. */
    public function clock(): string
    {
        return \App\Services\TelecomUsage::clock((float) $this->minutes);
    }

    public function customerCarrier(): BelongsTo
    {
        return $this->belongsTo(Carrier::class, 'customer_carrier_id');
    }

    public function enteredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'entered_by_id');
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function vendorCarrier(): BelongsTo
    {
        return $this->belongsTo(Carrier::class, 'vendor_carrier_id');
    }
}
