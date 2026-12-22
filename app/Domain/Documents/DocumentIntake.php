<?php

namespace App\Domain\Documents;

use App\Domain\Audit\AuditLog;
use App\Domain\Calendar\InviteReader;
use App\Domain\Gmail\AutoReads;
use App\Domain\Jobs\Opportunities;
use App\Domain\Jobs\OpportunityRules;
use App\Domain\Statements\StatementReads;
use App\Domain\Statements\StatementSpotter;
use App\Jobs\ReadDocument;
use App\Models\Document;
use App\Models\Setting;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;
use ZBateson\MailMimeParser\MailMimeParser;

/**
 * The single way documents enter the app, whether uploaded, emailed or sent by Telegram.
 * Stores the original, extracts text, unpacks email attachments, ignores exact duplicates,
 * and queues the AI read when AI reading is switched on. An email is also checked for work it may
 * offer (an availability check, a hold, an offer): read with AI when that's on, otherwise spotted
 * by its words (OpportunityRules). Either way it's only proposed, never made a job.
 *
 * Work mail Expend kept by itself (the hourly Gmail check, a PO search, a kept email's conversation, the forwarding
 * mailbox: meta auto_read) is read with AI without a press unless reading is Off, within the monthly cap and the hourly
 * allowance (Gmail\AutoReads), on the reads queue. Each top-level arrival is written to the read log
 * (document_arrivals): by which route, why it was kept and by which check.
 */
final class DocumentIntake
{
    public const MAX_BYTES = 30 * 1024 * 1024;

    /** Sources that bring documents in without you handing each one over: a Gmail search, the mailbox, a calendar entry's file. */
    private const ARRIVES_BY_ITSELF = ['gmail', 'email', 'drive'];

    /** The read log's routes (document_arrivals.channel); anything else is an upload. */
    private const CHANNELS = ['gmail', 'email', 'telegram', 'drive'];

    /**
     * Keep a document. Besides who it's from and when, $meta may say what kind it is when you said so ('kind': a
     * receipt from the phone, rather than 'unknown' until it's read), and 'read' => false when the caller queues the
     * AI read itself. For the read log: 'external_id' (the Gmail message id, or the mailbox's Message-ID), 'reason' (why
     * it was kept), 'mail_check_id' (the hourly check that kept it) and 'auto_read' (work mail read with AI on its own).
     *
     * An invitation file (.ics, text/calendar) is never read with AI (it lists every guest): Calendar\InviteReader reads
     * it exactly, and the email it came in goes on the entry's job when you or the rules put the entry on one.
     *
     * @throws \RuntimeException when the file couldn't be written (nothing is kept then)
     */
    public function store(string $contents, string $name, ?string $mime, string $source, array $meta = [], ?int $parentId = null): Document
    {
        if (strlen($contents) > self::MAX_BYTES) {
            throw new \InvalidArgumentException('That file is over 30 MB.');
        }

        $sha = hash('sha256', $contents);
        if ($existing = Document::query()->where('sha256', $sha)->first()) {
            if ($parentId === null) {
                self::arrived($existing, $source, $meta); // another arrival of the same file
            }

            return $existing;
        }

        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION)) ?: 'bin';
        $mime = $mime ?: self::guessMime($ext);
        $path = "documents/{$sha}.".preg_replace('/[^a-z0-9]/', '', $ext);
        // The local disk doesn't throw when a write fails: a document is never kept pointing at a file that isn't there.
        if (! Storage::disk('local')->put($path, $contents) || ! Storage::disk('local')->exists($path)) {
            throw new \RuntimeException('The file couldn’t be saved just now. Try again.');
        }

        $isEmail = $ext === 'eml' || $mime === 'message/rfc822';
        $invite = ! $isEmail && InviteReader::isInvite($name, $mime);
        $document = Document::query()->create([
            'parent_id' => $parentId,
            'source' => $source,
            'original_name' => mb_substr($name, 0, 250),
            'mime' => $mime,
            'size' => strlen($contents),
            'sha256' => $sha,
            'stored_path' => $path,
            'email_from' => isset($meta['from']) ? mb_substr($meta['from'], 0, 250) : null,
            'email_subject' => isset($meta['subject']) ? mb_substr($meta['subject'], 0, 500) : null,
            'received_at' => $meta['received_at'] ?? now(),
            'kind' => $isEmail ? 'email' : (isset($meta['kind'], Document::KINDS[$meta['kind']]) ? $meta['kind'] : 'unknown'),
            'status' => ($meta['held'] ?? false) ? 'held' : 'new',
            'error' => $meta['held_reason'] ?? null,
            'work_job_id' => $meta['work_job_id'] ?? null,
            'job_linked_by' => ($meta['work_job_id'] ?? null) ? ($meta['job_linked_by'] ?? 'you') : null,
        ]);

        if ($isEmail) {
            $this->unpackEmail($document, $contents, (bool) ($meta['auto_read'] ?? false));
        } else {
            $extracted = TextExtractor::extract(Storage::disk('local')->path($path), $mime, $name);
            $document->update(['text' => $extracted['text'], 'text_status' => $extracted['status']]);
            $statement = ! $invite && ! ($meta['held'] ?? false) && $this->spotStatement($document);
            if ($invite) {
                try {
                    InviteReader::read($document);
                } catch (Throwable $e) {
                    report($e); // a broken invitation stays a plain document
                }
            }
        }

        // What arrives by itself (a Gmail search, the mailbox) is received by the system; what you upload or send in
        // Telegram is yours.
        AuditLog::record('document.received', $document, null, ['name' => $name, 'source' => $source, 'size' => strlen($contents)], null,
            in_array($source, self::ARRIVES_BY_ITSELF, true) ? 'system' : null);
        if ($parentId === null) {
            self::arrived($document, $source, $meta);
        }
        if ($isEmail && ! ($meta['held'] ?? false)) {
            try {
                InviteReader::linkEmail($document->fresh());
            } catch (Throwable $e) {
                report($e);
            }
        }

        // 'read' => false: the caller reads it itself (the phone's receipts are read on their own queue: Quick\QuickEntries).
        $auto = (bool) ($meta['auto_read'] ?? false);
        if (($meta['held'] ?? false) === false && ($meta['read'] ?? true) !== false && ! $invite && ! self::readByCaller($source, $parentId)) {
            if ($isEmail) {
                $this->readOrSpot($document->fresh(), false, $auto);
            } elseif ($statement ?? false) {
                // A bank statement: its lines are read for importing (free, from its text), not by the per-page AI read.
            } elseif (self::aiReads($meta)) {
                $this->queueRead($document, $auto);
            }
        }

        return $document->fresh();
    }

    /**
     * A bank statement spotted by its words (Statements\StatementSpotter): filed as one, its lines read from its text
     * (no AI, nothing imported), and labelled so the generic AI read passes it by. True when it was one.
     */
    private function spotStatement(Document $document): bool
    {
        try {
            if (! StatementSpotter::looks($document)) {
                return false;
            }
            StatementSpotter::mark($document);
            app(StatementReads::class)->prepare($document->fresh(), false);
            NotRead::mark($document->fresh(), NotRead::STATEMENT);

            return true;
        } catch (Throwable $e) {
            report($e); // a statement that couldn't be read is still kept

            return false;
        }
    }

    /**
     * Whether a document is read with AI as it arrives: everything when reading is "Everything automatically"; work mail
     * Expend kept by itself (auto_read) unless reading is Off.
     */
    private static function aiReads(array $meta): bool
    {
        $setting = Setting::get('ai_extraction');

        return AiConfig::ready() && ($setting === 'on' || (($meta['auto_read'] ?? false) && $setting !== 'off'));
    }

    /**
     * Queue the AI read: work mail Expend kept by itself on the reads queue, within the hourly allowance (when the hour
     * is full it stays new and the next check queues it: AutoReads::drain); anything else as before.
     *
     * @return bool whether it was queued
     */
    private function queueRead(Document $document, bool $auto): bool
    {
        if ($auto) {
            return AutoReads::dispatch($document);
        }
        $document->update(['status' => 'queued']);
        ReadDocument::dispatch($document->id);

        return true;
    }

    /**
     * The read log (M5): one row each time a top-level document arrives, by which route (channel), why it was kept and
     * by which check. The same Gmail message (or mailbox Message-ID) seen twice is one row (unique channel and
     * external_id). A problem writing it never stops a document being kept.
     */
    private static function arrived(Document $document, string $source, array $meta): void
    {
        try {
            $external = isset($meta['external_id']) && $meta['external_id'] !== '' ? mb_substr((string) $meta['external_id'], 0, 191) : null;
            $at = $meta['received_at'] ?? $document->received_at;
            $from = $meta['from'] ?? $document->email_from;
            $subject = $meta['subject'] ?? $document->email_subject;
            DB::table('document_arrivals')->insertOrIgnore([
                'document_id' => $document->id,
                'channel' => in_array($source, self::CHANNELS, true) ? $source : 'upload',
                'external_id' => $external,
                'sender' => $from !== null && $from !== '' ? mb_substr((string) $from, 0, 300) : null,
                'subject' => $subject !== null && $subject !== '' ? mb_substr((string) $subject, 0, 500) : null,
                'occurred_at' => $at ? Carbon::parse($at)->format('Y-m-d H:i:s') : null,
                'observed_at' => now()->format('Y-m-d H:i:s'),
                'reason' => isset($meta['reason']) && $meta['reason'] !== '' ? mb_substr((string) $meta['reason'], 0, 40) : null,
                'mail_check_id' => isset($meta['mail_check_id']) ? (int) $meta['mail_check_id'] : null,
                'auto_read' => isset($meta['auto_read']) ? (bool) $meta['auto_read'] : null,
                'created_at' => now()->format('Y-m-d H:i:s'),
            ]);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * After an email is kept, look for work it may offer. With AI reading on, its body is read when it may be about
     * work (OpportunityRules::worthReading: it asks about work, its subject suggests it, it confirms or calls off work,
     * or it's a reply in a conversation that already has an opportunity). With $readLong (Gmail's searches, which pick
     * job emails), any email with enough to say is read, as before; so is one you forwarded yourself with nothing else
     * in it to read. Anything else (a hotel booking a filter forwarded, say) isn't sent to the AI. When the AI won't
     * read it, the rules look for an obvious offer of work by its words.
     *
     * $auto: work mail Expend kept by itself, read with AI unless reading is Off, within the hourly allowance; when the
     * hour has no room it waits (left new) for the next check, and isn't spotted meanwhile (the read will be).
     *
     * @return 'read'|'waiting'|'spotted'|null
     */
    public function readOrSpot(Document $email, bool $readLong = false, bool $auto = false): ?string
    {
        if ($email->kind !== 'email' || $email->status !== 'new') {
            return null; // held for your approval, or already read
        }
        if (self::aiReads(['auto_read' => $auto]) && self::worthReading($email, $readLong)) {
            return $this->queueRead($email, $auto) ? 'read' : 'waiting';
        }
        try {
            return app(OpportunityRules::class)->spot($email) ? 'spotted' : null;
        } catch (Throwable $e) {
            report($e); // a problem spotting work never stops an email being kept

            return null;
        }
    }

    /**
     * Whether an email's own words are worth the AI's read (readOrSpot): it may be about work, or (with $readLong, as
     * Gmail's searches pick job emails) it has enough to say, or you forwarded it with nothing else in it to read.
     */
    public static function worthReading(Document $email, bool $readLong = false): bool
    {
        $long = mb_strlen((string) $email->text) > 300;

        return OpportunityRules::worthReading($email)
            || ($long && ($readLong || (self::fromYou($email) && ! $email->children()->where('kind', '!=', 'email')->exists())));
    }

    /** Sent (or forwarded) by you, from one of your own addresses. */
    private static function fromYou(Document $email): bool
    {
        return preg_match('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', (string) $email->email_from, $m) === 1
            && isset(Opportunities::ownAddresses()[strtolower($m[0])]);
    }

    /**
     * Whoever passed this in reads it themselves: Gmail's scanner, once it has logged the message (so its thread is
     * known), and Telegram, which reads what you send it and replies with what it found (reading it here too would
     * read it twice).
     */
    private static function readByCaller(string $source, ?int $parentId): bool
    {
        if ($parentId !== null) {
            return false;
        }

        return $source === 'gmail' || ($source === 'telegram' && Setting::get('ai_extraction') !== 'off' && AiConfig::ready());
    }

    private function unpackEmail(Document $document, string $raw, bool $auto = false): void
    {
        $message = (new MailMimeParser)->parse($raw, false);

        $document->update([
            'email_from' => $document->email_from ?? (($from = $message->getHeaderValue('From')) ? mb_substr($from, 0, 250) : null),
            'email_subject' => $document->email_subject ?? mb_substr((string) $message->getHeaderValue('Subject'), 0, 500),
            'text' => self::emailText($raw),
            'text_status' => 'extracted',
        ]);

        foreach ($message->getAllAttachmentParts() as $part) {
            $name = $part->getFilename() ?: 'attachment';
            $content = $part->getContent();
            if ($content === null || $content === '' || str_starts_with((string) $part->getContentType(), 'image/') && strlen($content) < 15_000) {
                continue; // skip empty parts and small inline images such as logos and signatures
            }
            $this->store($content, $name, $part->getContentType(), $document->source, [
                'from' => $document->email_from, 'subject' => $document->email_subject, 'received_at' => $document->received_at,
                'work_job_id' => $document->work_job_id, 'job_linked_by' => $document->job_linked_by, 'held' => $document->status === 'held', 'held_reason' => $document->error,
                'auto_read' => $auto,
            ], $document->id);
        }
    }

    /** The headers and body text of an email, as stored for checking quotes against. */
    public static function emailText(string $raw): string
    {
        $message = (new MailMimeParser)->parse($raw, false);
        $body = $message->getTextContent() ?? self::htmlText((string) $message->getHtmlContent());
        $header = 'From: '.$message->getHeaderValue('From')."\nTo: ".$message->getHeaderValue('To')."\nDate: ".$message->getHeaderValue('Date')."\nSubject: ".$message->getHeaderValue('Subject');

        return trim($header."\n\n".preg_replace("/\n{3,}/", "\n\n", (string) $body));
    }

    /**
     * An HTML-only email's text, with a line break where each block ended (a paragraph, a line break, a quoted
     * reply), so a quoted email's "From: … Sent: …" header stays on lines of its own (and is recognised as one), and
     * entities read as the characters they stand for.
     */
    public static function htmlText(string $html): string
    {
        $html = preg_replace('#<(script|style|head)\b[^>]*>.*?</\1\s*>#is', ' ', $html) ?? $html;
        $html = preg_replace('#<br\s*/?>|</(p|div|blockquote|tr|li|h[1-6]|table|ul|ol)\s*>|<(hr)\b[^>]*>#i', "\n", $html) ?? $html;
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = str_replace("\u{00A0}", ' ', $text);
        $text = preg_replace('/[ \t]+/u', ' ', $text) ?? $text;

        return trim(preg_replace("/[ \t]*\n[ \t]*/", "\n", $text) ?? $text);
    }

    public static function guessMime(string $ext): string
    {
        return match ($ext) {
            'pdf' => 'application/pdf',
            'jpg', 'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
            'heic' => 'image/heic',
            'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'eml' => 'message/rfc822',
            'ics' => 'text/calendar',
            'txt', 'md' => 'text/plain',
            'csv' => 'text/csv',
            default => 'application/octet-stream',
        };
    }
}
