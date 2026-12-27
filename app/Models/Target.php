<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use App\Models\Concerns\Audited;

class Target extends Model
{
    use HasUlids, Audited;

    protected $guarded = ['id'];

    /** Weeks start on Monday, whatever day was picked. Whole days only, so counting never misses the first hours. */
    protected static function booted(): void
    {
        static::saving(function (self $t) {
            $t->week_start = \Carbon\CarbonImmutable::parse($t->week_start)->startOfWeek(\Carbon\CarbonInterface::MONDAY)->toDateString();
        });
    }

    protected function casts(): array
    {
        return [
            'week_start' => 'date',
            'target' => 'decimal:2',
            'achieved' => 'decimal:2',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    public function keyResult(): BelongsTo
    {
        return $this->belongsTo(KeyResult::class, 'key_result_id');
    }

    public function setBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'set_by_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
