<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What Expend read from a PDF bank or credit card statement: its account details, period, opening and closing balances
 * and lines, each line checked against the statement's own text. A card statement's balances are what you owe
 * (positive owed, negative in credit), as a card's StatementBalance is kept; its lines are signed as Expend signs every
 * line (spending negative, a payment or refund positive). Nothing here counts anywhere: lines are only imported (as an
 * ImportBatch) when you press Import on the statement's page.
 */
class StatementRead extends Model
{
    public const STATUSES = ['read', 'partial', 'failed', 'waiting_budget', 'needs_ai'];

    protected $guarded = ['id'];

    protected $casts = [
        'lines' => 'array', 'period_start' => 'date', 'period_end' => 'date', 'opening_pence' => 'integer', 'closing_pence' => 'integer',
        'dismissed_at' => 'datetime', 'hidden_at' => 'datetime', 'cost_usd' => 'float',
        // Your choices of money in or out, by line key (StatementReads::lineKey): 'in' or 'out'. Kept through re-reads.
        'directions' => 'array', 'covered_at' => 'datetime', 'covered_account_id' => 'integer',
    ];

    /** A credit card statement (kind credit_card), not a bank's. */
    public function isCard(): bool
    {
        return $this->kind === 'credit_card';
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /** The account you said already holds every line ("Everything's already in Expend"). */
    public function coveredAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'covered_account_id');
    }
}
