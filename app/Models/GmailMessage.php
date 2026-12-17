<?php

namespace App\Models;

use App\Domain\Gmail\GmailClient;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GmailMessage extends Model
{
    protected $fillable = ['message_id', 'thread_id', 'search', 'email_from', 'subject', 'sent_at', 'document_id', 'status', 'error', 'thread_checked_at', 'account'];

    protected $casts = ['sent_at' => 'datetime', 'thread_checked_at' => 'datetime'];

    /**
     * Emails kept from the Google account Expend reads now: their ids mean something there. One kept before any account
     * change has no account (it's this one's); a change gives the old account's emails its name.
     */
    public function scopeThisAccount(Builder $query): Builder
    {
        $account = GmailClient::account();

        return $query->where(fn (Builder $q) => $q->whereNull($q->qualifyColumn('account'))
            ->when($account !== null, fn (Builder $q) => $q->orWhere($q->qualifyColumn('account'), $account)));
    }

    /** Whether this email came from the Google account Expend reads now. */
    public function inThisAccount(): bool
    {
        return $this->account === null || $this->account === GmailClient::account();
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class);
    }
}
