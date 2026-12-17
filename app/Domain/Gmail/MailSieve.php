<?php

namespace App\Domain\Gmail;

use App\Domain\Clients\ClientDomains;
use App\Domain\Invoices\InvoicePayments;
use App\Domain\Jobs\Opportunities;
use App\Models\Document;
use App\Models\GmailFlag;
use App\Models\GmailMessage;
use App\Models\Invoice;
use App\Models\InvoiceEmail;
use App\Models\PoRequest;

/**
 * The keep rules of the hourly Gmail check: from a message's headers, labels and attachment names only (never its
 * body), whether it looks like work. The first rule that matches is the reason it was kept, or the reason it was
 * skipped. Skipped mail is never fetched or stored: the check only counts it.
 *
 * In order: Sent and drafts, then spam, trash and chats, then your own mail (not a forward) are dropped. Kept: a reply
 * in an unpaid invoice's conversation, in a PO request's, in one carrying Expend/Needs you, in an enquiry's, or in a
 * job's; a calendar invitation; from a client; remittance words; PO words; a document attached (not in Promotions,
 * Social or Forums); a forward you sent yourself. Anything else in Promotions, Social or Forums is skipped as
 * promotions, the rest as not work.
 */
final class MailSieve
{
    /** Attachments that make an email worth keeping. */
    public const ATTACHMENTS = ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'odt', 'ods', 'ppt', 'pptx'];

    /** Gmail's tabs for what isn't personal mail. */
    public const QUIET_CATEGORIES = ['CATEGORY_PROMOTIONS', 'CATEGORY_SOCIAL', 'CATEGORY_FORUMS'];

    /** Every reason an email is kept, in the order the rules are tried. */
    public const KEEP = ['invoice_thread', 'po_request', 'needs_you', 'enquiry', 'job_email', 'invite', 'client', 'remittance', 'po_words', 'attachment', 'you_forwarded'];

    /** Every reason one is skipped (gone: deleted between being listed and being looked at). */
    public const SKIP = ['sent', 'spam', 'from_you', 'promotions', 'not_work', 'gone'];

    private const REMITTANCE = '/remittance|payment\s+advice|we(?:\'|’)?ve\s+paid|we\s+have\s+paid|payment\s+(?:made|sent|processed)|bacs\s+advice/i';

    /** "has been paid" is a remittance only about an invoice: "your room has been paid for" isn't one. */
    private const BEEN_PAID = '/has\s+been\s+paid/i';

    private const INVOICE_WORD = '/\binvoices?\b|(?<![A-Za-z])INV(?![a-z])/i';

    /** "PO" or "P.O." as a word, in capitals only ("report" and "Polo" don't count). */
    private const PO_WORD = '/(?<![A-Za-z])P\.?O\.?(?![A-Za-z])/';

    private const PO_PHRASE = '/purchase[\s_-]*order|order[\s_-]*number/i';

    /**
     * @param  array<string, true>  $own  your own addresses
     * @param  array<string, int|null>  $domains  clients' domains
     * @param  array<string, int|null>  $addresses  clients' free-mail addresses
     * @param  array<string, true>  $invoiceThreads
     * @param  array<string, true>  $invoiceIds  Message-IDs of invoice emails (no angle brackets, small letters)
     * @param  array<string, true>  $poThreads
     * @param  array<string, true>  $poIds
     * @param  array<string, true>  $needsYouThreads
     * @param  array<string, int>  $enquiryThreads
     * @param  array<string, true>  $jobThreads
     */
    public function __construct(
        private array $own = [],
        private array $domains = [],
        private array $addresses = [],
        private array $invoiceThreads = [],
        private array $invoiceIds = [],
        private array $poThreads = [],
        private array $poIds = [],
        private array $needsYouThreads = [],
        private array $enquiryThreads = [],
        private array $jobThreads = [],
    ) {}

    /** The rules with what they need loaded once, for one run of the check. */
    public static function forRun(): self
    {
        $clients = ClientDomains::all();

        $invoiceThreads = [];
        $invoiceIds = [];
        $payable = Invoice::query()->whereIn('status', InvoicePayments::PAYABLE)->pluck('message_id', 'id');
        foreach ($payable as $messageId) {
            if (is_string($messageId) && $messageId !== '') {
                $invoiceIds[self::bare($messageId)] = true;
            }
        }
        foreach ($payable->keys()->chunk(500) as $chunk) {
            foreach (InvoiceEmail::query()->whereIn('invoice_id', $chunk->all())->get(['gmail_thread_id', 'rfc_message_id']) as $row) {
                if ($row->gmail_thread_id) {
                    $invoiceThreads[(string) $row->gmail_thread_id] = true;
                }
                if ($row->rfc_message_id) {
                    $invoiceIds[self::bare((string) $row->rfc_message_id)] = true;
                }
            }
        }

        $poThreads = [];
        $poIds = [];
        foreach (PoRequest::query()->get(['gmail_thread_id', 'rfc_message_id']) as $row) {
            if ($row->gmail_thread_id) {
                $poThreads[(string) $row->gmail_thread_id] = true;
            }
            if ($row->rfc_message_id) {
                $poIds[self::bare((string) $row->rfc_message_id)] = true;
            }
        }

        $needsYou = GmailFlag::query()->whereNotNull('labelled_at')->whereNull('unlabelled_at')->whereNotNull('thread_id')->pluck('thread_id')
            ->mapWithKeys(fn ($t) => [(string) $t => true])->all();

        return new self(Opportunities::ownAddresses(), $clients['domains'], $clients['addresses'], $invoiceThreads, $invoiceIds, $poThreads, $poIds,
            $needsYou, Opportunities::gmailThreadSet(), self::jobThreads());
    }

    /**
     * Whether to keep a message, from GmailClient::meta(): the reason it's kept, or the reason it's skipped.
     *
     * @return array{keep: bool, reason: string}
     */
    public function reason(array $meta): array
    {
        $labels = array_map('strval', (array) ($meta['labels'] ?? []));
        if (array_intersect($labels, ['SENT', 'DRAFT']) !== []) {
            return self::skip('sent');
        }
        if (array_intersect($labels, ['SPAM', 'TRASH', 'CHAT']) !== []) {
            return self::skip('spam');
        }
        $from = mb_strtolower(trim((string) ($meta['from'] ?? '')));
        $subject = (string) ($meta['subject'] ?? '');
        $mine = $from !== '' && isset($this->own[$from]);
        $forward = preg_match('/^\s*fwd?\s*:/i', $subject) === 1;
        if ($mine && ! $forward) {
            return self::skip('from_you');
        }

        $thread = isset($meta['thread_id']) ? (string) $meta['thread_id'] : '';
        $replyTo = self::messageIds(($meta['in_reply_to'] ?? '').' '.($meta['references'] ?? ''));
        if (($thread !== '' && isset($this->invoiceThreads[$thread])) || array_intersect_key($replyTo, $this->invoiceIds) !== []) {
            return self::keep('invoice_thread');
        }
        if (($thread !== '' && isset($this->poThreads[$thread])) || array_intersect_key($replyTo, $this->poIds) !== []) {
            return self::keep('po_request');
        }
        if ($thread !== '' && isset($this->needsYouThreads[$thread])) {
            return self::keep('needs_you');
        }
        if ($thread !== '' && isset($this->enquiryThreads[$thread])) {
            return self::keep('enquiry');
        }
        if ($thread !== '' && isset($this->jobThreads[$thread])) {
            return self::keep('job_email');
        }

        $files = array_values(array_filter((array) ($meta['files'] ?? []), 'is_array'));
        foreach ($files as $file) {
            if (in_array(mb_strtolower((string) ($file['mime'] ?? '')), GmailClient::CALENDAR_TYPES, true) || str_ends_with(mb_strtolower((string) ($file['name'] ?? '')), '.ics')) {
                return self::keep('invite');
            }
        }

        $domain = ClientDomains::domainOf($from);
        if (! $mine && $from !== '' && (array_key_exists($from, $this->addresses) || ($domain !== null && ! ClientDomains::freeMail($domain) && array_key_exists($domain, $this->domains)))) {
            return self::keep('client');
        }

        $names = array_values(array_filter(array_map(fn ($f) => (string) ($f['name'] ?? ''), $files), fn ($n) => $n !== ''));
        $words = implode("\n", [$subject, ...$names]);
        if (self::remittance($words)) {
            return self::keep('remittance');
        }
        if (self::poWords($words)) {
            return self::keep('po_words');
        }
        $quiet = array_intersect($labels, self::QUIET_CATEGORIES) !== [];
        if (! $quiet && self::hasDocument($names)) {
            return self::keep('attachment');
        }
        if ($mine && $forward) {
            return self::keep('you_forwarded');
        }

        return self::skip($quiet ? 'promotions' : 'not_work');
    }

    /**
     * Whether an email judged on its headers alone (GmailClient::meta without parts) may carry a file its headers can't
     * show (a PDF, an invitation), so its parts are worth reading (60 more quota units): any mixed or other multipart
     * email, one whose type isn't known, an invitation from Outlook (Content-Class calendarmessage), or a text and HTML
     * email from a person (not a mailing list or Gmail's promotions, social or forums tabs), where an invitation may
     * sit beside the words. A plain one-part email never; nor a list's newsletter, whose parts are its words.
     */
    public static function mayHoldFiles(array $meta): bool
    {
        if (($meta['parts'] ?? true) === true) {
            return false; // read already
        }
        $type = mb_strtolower(trim((string) ($meta['content_type'] ?? '')));
        if (str_contains(mb_strtolower((string) ($meta['content_class'] ?? '')), 'calendarmessage')) {
            return true;
        }
        if ($type === 'multipart/alternative') {
            $quiet = array_intersect(array_map('strval', (array) ($meta['labels'] ?? [])), self::QUIET_CATEGORIES) !== [];

            return ! $quiet && trim((string) ($meta['list_unsubscribe'] ?? '')) === '';
        }

        return $type === '' || ! str_starts_with($type, 'text/');
    }

    /** Whether an email's subject or attachment names look like a PO (rule po_words or attachment): M2's broad-pass test. */
    public static function looksLikePo(?string $subject, array $fileNames): bool
    {
        $names = array_values(array_filter(array_map('strval', $fileNames), fn ($n) => $n !== ''));

        return self::poWords(implode("\n", [(string) $subject, ...$names])) || self::hasDocument($names);
    }

    /**
     * Whether text has remittance words ("remittance", "payment advice", "we've paid", "BACS advice" and the like), or
     * says something "has been paid" where it also speaks of an invoice ("Invoice INV-0042 has been paid").
     */
    public static function remittance(string $text): bool
    {
        return preg_match(self::REMITTANCE, $text) === 1
            || (preg_match(self::BEEN_PAID, $text) === 1 && preg_match(self::INVOICE_WORD, $text) === 1);
    }

    /** Whether text has "PO" or "P.O." as a word (capitals only), or "purchase order" or "order number" (any case). */
    public static function poWords(string $text): bool
    {
        return preg_match(self::PO_WORD, $text) === 1 || preg_match(self::PO_PHRASE, $text) === 1;
    }

    /** @param  list<string>  $names */
    private static function hasDocument(array $names): bool
    {
        foreach ($names as $name) {
            if (in_array(mb_strtolower(pathinfo($name, PATHINFO_EXTENSION)), self::ATTACHMENTS, true)) {
                return true;
            }
        }

        return false;
    }

    /** The conversations with an email Expend kept that is linked to a job (itself, or an attachment in it). */
    private static function jobThreads(): array
    {
        $docs = Document::query()->whereNotNull('work_job_id')->whereNull('parent_id')->pluck('id')
            ->merge(Document::query()->whereNotNull('work_job_id')->whereNotNull('parent_id')->pluck('parent_id'))
            ->unique()->values();
        $out = [];
        foreach ($docs->chunk(500) as $chunk) {
            foreach (GmailMessage::query()->whereIn('document_id', $chunk->all())->whereNotNull('thread_id')->pluck('thread_id') as $thread) {
                $out[(string) $thread] = true;
            }
        }

        return $out;
    }

    /** @return array<string, true> the Message-IDs in an In-Reply-To or References header (bare, small letters) */
    public static function messageIds(string $header): array
    {
        preg_match_all('/<([^<>\s]+)>/', $header, $m);
        $out = [];
        foreach ($m[1] as $id) {
            $out[mb_strtolower($id)] = true;
        }

        return $out;
    }

    /** A Message-ID without its angle brackets, in small letters. */
    public static function bare(string $messageId): string
    {
        return mb_strtolower(trim($messageId, " \t<>"));
    }

    private static function keep(string $reason): array
    {
        return ['keep' => true, 'reason' => $reason];
    }

    private static function skip(string $reason): array
    {
        return ['keep' => false, 'reason' => $reason];
    }
}
