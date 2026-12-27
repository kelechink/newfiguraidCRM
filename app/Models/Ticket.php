<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use App\Models\Concerns\Audited;

class Ticket extends Model
{
    use HasUlids, Audited;

    protected $guarded = ['id'];

    /** Stamp when a ticket is closed (by staff or the WHMCS sync), so closed complaints can be counted. Reopening clears it. */
    protected static function booted(): void
    {
        static::updating(function (self $t) {
            if (! $t->isDirty('status')) {
                return;
            }
            $closed = in_array(strtolower((string) $t->status), self::CLOSED, true);
            $t->resolved_at = $closed ? ($t->resolved_at ?? now()) : null;
        });
    }

    public const CLOSED = ['resolved', 'closed'];

    protected function casts(): array
    {
        return [
            'due_at' => 'datetime',
            'resolved_at' => 'datetime',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assignee_id');
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'contact_id');
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class, 'conversation_id');
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(BusinessUnit::class, 'unit_id');
    }
}
