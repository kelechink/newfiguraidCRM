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
            'minutes' => 'decimal:2',
            'sell_rate' => 'decimal:6',
            'buy_rate' => 'decimal:6',
            'revenue' => 'decimal:4',
            'cost' => 'decimal:4',
            'deck_rate' => 'decimal:6',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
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
