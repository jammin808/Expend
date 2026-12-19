<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Your tick to add the late-payment charges to an invoice's next reminder (Invoices\LateCharges), one row per invoice:
 * an issued invoice never changes, so the tick lives here. Ticked again after unticking, the same row is used. The
 * charges themselves are worked out afresh each day and frozen only on the reminder that carries them.
 */
class InvoiceLateClaim extends Model
{
    protected $fillable = ['invoice_id', 'ticked_at', 'ticked_by', 'withdrawn_at'];

    protected $casts = ['invoice_id' => 'integer', 'ticked_at' => 'datetime', 'withdrawn_at' => 'datetime'];

    /** Claims that are on: ticked and not taken off since. */
    public function scopeOn(Builder $query): Builder
    {
        return $query->whereNull($query->qualifyColumn('withdrawn_at'))->whereNotNull($query->qualifyColumn('ticked_at'));
    }

    public function isOn(): bool
    {
        return $this->ticked_at !== null && $this->withdrawn_at === null;
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }
}
