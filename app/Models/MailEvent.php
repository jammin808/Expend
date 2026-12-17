<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A reply in an unpaid invoice's conversation, or a remittance email: a to-do item until it's dealt with. Nothing is
 * marked paid from an email: the bank stays the proof. The sender is kept as a display name only, never an address.
 */
class MailEvent extends Model
{
    public const KINDS = ['reply', 'remittance'];

    protected $guarded = ['id'];

    protected $casts = [
        'document_id' => 'integer', 'invoice_id' => 'integer', 'client_id' => 'integer', 'amount_minor' => 'integer',
        'received_at' => 'datetime', 'resolved_at' => 'datetime',
    ];

    /**
     * Its to-do key, by its email (the document) rather than this row's id, so a dismissal or a finding never passes to
     * another email when the table is made again (a rollback and redeploy starts the ids again): inv_reply:{invoice}:
     * {document} and remit:{document}. One whose email was deleted from Expend keeps its own id ("remit:e12").
     */
    public function todoKey(): string
    {
        $ref = $this->document_id !== null ? (string) $this->document_id : 'e'.$this->id;

        return $this->kind === 'reply' ? 'inv_reply:'.$this->invoice_id.':'.$ref : 'remit:'.$ref;
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class);
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }
}
