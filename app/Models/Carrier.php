<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use App\Models\Concerns\Audited;

class Carrier extends Model
{
    use HasUlids, SoftDeletes, Audited;

    protected $guarded = ['id', 'prepaid_balance', 'suspended_at'];

    protected function casts(): array
    {
        return [
            'credit_limit' => 'decimal:2',
            'auto_invoice' => 'boolean',
            'prepaid_balance' => 'decimal:2',
            'low_balance_threshold' => 'decimal:2',
            'cycle_anchor' => 'date',
            'suspended_at' => 'datetime',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
            'deleted_at' => 'datetime',
        ];
    }

    public function accountManager(): BelongsTo
    {
        return $this->belongsTo(User::class, 'account_manager_id');
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'contact_id');
    }

    public function contacts(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(CarrierContact::class);
    }

    public function documents(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(CarrierDocument::class);
    }

    public function rates(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(Rate::class);
    }

    /** Addresses that receive this carrier's invoices: [to, cc[]]. */
    public function invoiceRecipients(): array
    {
        $split = fn ($v) => collect(preg_split('/[\s,;]+/', (string) $v))->map(fn ($e) => strtolower(trim($e)))->filter(fn ($e) => filter_var($e, FILTER_VALIDATE_EMAIL))->unique()->values()->all();
        $to = $split($this->billing_email);

        return [$to, array_values(array_diff($split($this->billing_cc), $to))];
    }
}
