<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Each time a document arrived, by which route (channel) and why it was kept (reason): the read log under Gmail in
 * Settings › Integrations. One row per Gmail message (unique channel and external id), however often it's found.
 */
class DocumentArrival extends Model
{
    public const UPDATED_AT = null;

    public const CHANNELS = ['upload', 'email', 'gmail', 'telegram', 'drive'];

    /** Why it was kept, in words (the reason codes of GmailChangeCheck, the PO searches, the mailbox). */
    public const WORDS = [
        'client' => 'From a client',
        'po_words' => 'Mentions a PO',
        'attachment' => 'Has a PDF or document attached',
        'remittance' => 'Looks like a remittance',
        'invoice_thread' => 'A reply about an invoice',
        'po_request' => 'A reply to your PO request',
        'needs_you' => 'In a conversation that needs you',
        'enquiry' => 'In an enquiry’s conversation',
        'job_email' => 'In a job’s conversation',
        'invite' => 'A calendar invitation',
        'you_forwarded' => 'You forwarded it',
        'same_conversation' => 'In the same conversation as a job’s email',
        'po_number' => 'Has the job’s PO number',
        'client_po' => 'Found looking for a job’s PO',
        'broad' => 'Found by the job’s Gmail search',
        'forwarded' => 'Forwarded to your Expend mailbox',
        'held' => 'Forwarded, held for you to approve',
        'calendar_file' => 'Attached to a calendar entry',
    ];

    /** The built-in searches' names in "Found by the … search". */
    private const SEARCHES = ['hotels' => 'hotels', 'travel' => 'travel', 'job_documents' => 'job documents', 'opportunities' => 'enquiries', 'job' => 'job'];

    protected $guarded = ['id'];

    protected $casts = [
        'document_id' => 'integer', 'mail_check_id' => 'integer', 'auto_read' => 'boolean',
        'occurred_at' => 'datetime', 'observed_at' => 'datetime',
    ];

    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class);
    }

    /**
     * Who an email is from, for showing: the display name ("Acme Events"), or the domain when there's none
     * ("acme-events.example.test"); never the address.
     */
    public static function senderName(?string $from): ?string
    {
        $from = trim((string) $from);
        if ($from === '') {
            return null;
        }
        if (preg_match('/^\s*"?([^"<]*?)"?\s*<[^>]*>/', $from, $m) === 1 && trim($m[1]) !== '' && ! str_contains($m[1], '@')) {
            return mb_substr(trim($m[1]), 0, 120);
        }
        if (preg_match('/@([A-Z0-9.\-]+\.[A-Z]{2,})/i', $from, $m) === 1) {
            return mb_strtolower($m[1]);
        }

        return str_contains($from, '@') ? null : mb_substr($from, 0, 120);
    }

    /** A reason code in words: "Mentions a PO", "Found by the hotels search". */
    public static function words(?string $reason): ?string
    {
        if ($reason === null || $reason === '') {
            return null;
        }
        if (str_starts_with($reason, 'search:')) {
            $search = substr($reason, 7);

            return 'Found by the '.(self::SEARCHES[$search] ?? str_replace('_', ' ', $search)).' search';
        }

        return self::WORDS[$reason] ?? null;
    }
}
