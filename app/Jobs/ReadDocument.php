<?php

namespace App\Jobs;

use App\Domain\Ai\AiUsage;
use App\Domain\Ai\DocumentReader;
use App\Domain\Calendar\InviteReader;
use App\Domain\Documents\NotRead;
use App\Domain\Jobs\Opportunities;
use App\Domain\Quick\QuickReadCheck;
use App\Domain\Statements\StatementReads;
use App\Domain\Statements\StatementSpotter;
use App\Domain\Telegram\Telegram;
use App\Domain\Verification\Verifier;
use App\Models\CalendarInvite;
use App\Models\Document;
use App\Models\QuickEntry;
use App\Models\Setting;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Reads a document with AI. Its calls are made for reading (AiUsage purposes: reading's share of the month's cap, once
 * the nightly cycle is on).
 *
 * Once the cycle is on, a read refused for want of AI budget (the month's cap, or reading's share of it) isn't a
 * failure: the document is left waiting_budget, and the nightly cycle (acquire.retry_reads) reads it again once there's
 * room. While the cycle is off or on trial nothing reads it again on its own, so it's failed, as before, where Read with
 * AI and the to-do list offer it again. Work mail read on its own ($auto) waits either way: the hourly Gmail check reads
 * it again (Gmail\AutoReads::drain).
 */
class ReadDocument implements ShouldQueue
{
    use Queueable;

    /** A document whose read waits for AI budget. */
    public const WAITING = 'waiting_budget';

    public int $tries = 1;

    public int $timeout = 300;

    /**
     * @param  bool  $auto  work mail Expend kept and reads on its own (Stage M, M2): refused for want of budget, it
     *                      waits (waiting_budget) whether or not the cycle is on, and the hourly Gmail check queues it
     *                      again once the cap allows (Gmail\AutoReads::drain)
     */
    public function __construct(public int $documentId, public ?string $telegramChatId = null, public bool $auto = false) {}

    public function handle(DocumentReader $reader, Verifier $verifier): void
    {
        $document = Document::query()->find($this->documentId);
        if (! $document || $document->status === 'held') {
            return;
        }
        // Labelled as needing no AI read (NotRead) after this read was queued: the hourly and daily reads pass it by.
        if ($this->auto && $document->status === NotRead::STATUS) {
            return;
        }
        // An invitation file lists every guest: it's read exactly (Calendar\InviteReader), never with AI.
        if (InviteReader::isInviteDocument($document)) {
            if ($document->status === 'queued') {
                CalendarInvite::query()->where('document_id', $document->id)->exists()
                    ? NotRead::mark($document, NotRead::INVITE)
                    : $document->update(['status' => 'new']);
            }

            return;
        }

        // A bank statement: its lines are read for importing (from its text, and with AI only if that's not enough),
        // never by the per-page read, and nothing is imported until you press Import in the app.
        if (StatementSpotter::looks($document)) {
            try {
                StatementSpotter::mark($document);
                $read = app(StatementReads::class)->prepare($document->fresh(), true);
                NotRead::mark($document->fresh(), NotRead::STATEMENT);
            } catch (Throwable $e) {
                report($e);
                $read = null;
            }
            if ($this->telegramChatId && $read) {
                Telegram::statementReply($document->fresh(), $read, $this->telegramChatId);
            }
            if ($read) {
                return;
            }
        }

        AiUsage::withPurpose('reading', function () use (&$document, $reader, $verifier) {
            try {
                $document->update(['status' => 'queued']);
                $document = $reader->read($document);
                // A photo from the phone is checked against what you typed (QuickReadCheck), not read a second time.
                $quick = QuickEntry::query()->where('document_id', $document->id)->exists();
                try {
                    $verifier->document($document, ! $quick && $document->text_status !== 'extracted' && Setting::get('ai_extraction') === 'on');
                } catch (Throwable $e) {
                    report($e);
                }
                if ($quick) {
                    try {
                        app(QuickReadCheck::class)->afterRead($document);
                    } catch (Throwable $e) {
                        report($e);
                    }
                }
                // Work it may offer (an availability check, a hold, an offer): proposed, never made a job by itself.
                try {
                    app(Opportunities::class)->fromDocument($document);
                } catch (Throwable $e) {
                    report($e);
                }
                FindJobs::dispatch();
            } catch (Throwable $e) {
                // Out of AI budget, with the cycle on (or work mail read on its own): it waits and is read again when
                // there's room. Anything else failed.
                $document->update(['status' => AiUsage::refused($e) && (AiUsage::sharesApply() || $this->auto) ? self::WAITING : 'failed', 'error' => mb_substr($e->getMessage(), 0, 1000)]);
                report($e);
            }
        });

        if ($this->telegramChatId) {
            // The summary, and for a receipt the offer to add it (Telegram::readReply).
            Telegram::readReply($document->fresh(['facts', 'job']), $this->telegramChatId);
        }
    }
}
