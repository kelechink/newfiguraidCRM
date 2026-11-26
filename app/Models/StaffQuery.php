<?php

namespace App\Models;

use App\Models\Concerns\Audited;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A query from a unit head to a team member; HR / admins close it and decide any outcome. */
class StaffQuery extends Model
{
    use Audited, HasUlids;

    public const OUTCOMES = ['no_action' => 'No further action', 'warning' => 'Verbal / written warning', 'refer_hr' => 'Referred for HR review', 'deduction' => 'Deduction applied by HR'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['respond_by' => 'date', 'responded_at' => 'datetime', 'closed_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function issuedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by_id');
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(BusinessUnit::class, 'unit_id');
    }

    public function closedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by_id');
    }
}
