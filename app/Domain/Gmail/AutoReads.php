<?php

namespace App\Domain\Gmail;

use App\Domain\Ai\AiUsage;
use App\Domain\Calendar\InviteReader;
use App\Domain\Documents\AiConfig;
use App\Domain\Documents\DocumentIntake;
use App\Domain\Intel\Cycle\Steps\AcquireRetryReads;
use App\Domain\Quick\QuickEntries;
use App\Jobs\ReadDocument;
use App\Models\Document;
use App\Models\DocumentArrival;
use App\Models\Setting;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Work mail read with AI without a press (Stage M, M2): what the hourly Gmail check, a PO search, a kept email's
 * conversation and the forwarding mailbox keep is read on its own, on the "reads" queue (so a Telegram press on the
 * default queue always goes first), within the monthly AI cap and at most PER_HOUR reads queued in a clock hour (an
 * email and each of its attachments count one each). So a burst of mail, or a PO search's noise, can't spend the
 * month's cap at once, and real job mail is never stuck behind it: what the hour has no room for waits (its arrival
 * keeps auto_read) and is queued by the next check (drain()), oldest first.
 */
final class AutoReads
{
    /** Automatic reads queued in one clock hour (London time), at most. */
    public const PER_HOUR = 10;

    /** Mail older than this isn't read on its own: it waits for a press. */
    public const DAYS = GmailScanner::AUTO_READ_DAYS;

    /** Whether this hour has room for one more automatic read; takes it when it has. */
    public static function take(): bool
    {
        $key = self::key();
        Cache::add($key, 0, now()->addHours(2));
        $n = (int) Cache::increment($key);
        if ($n > self::PER_HOUR) {
            Cache::decrement($key);

            return false;
        }

        return true;
    }

    /** The automatic reads queued so far this hour. */
    public static function used(): int
    {
        return (int) Cache::get(self::key(), 0);
    }

    /**
     * Queue one automatic read on the reads queue, when the hour has room. False (and the document left as it is) when
     * it hasn't: it waits for the next check.
     */
    public static function dispatch(Document $document): bool
    {
        if (! self::take()) {
            return false;
        }
        $document->update(['status' => 'queued', 'error' => null]);
        ReadDocument::dispatch($document->id, null, true)->onQueue(QuickEntries::READ_QUEUE);

        return true;
    }

    /**
     * The hourly check's step: queue what waits to be read, oldest first, while the hour has room and the month's cap
     * has about a read's worth left for reading. Returns how many were queued.
     */
    public static function drain(int $max = self::PER_HOUR): int
    {
        if (! self::on()) {
            return 0;
        }
        $queued = 0;
        foreach (self::waitingDocuments()->take($max) as $document) {
            if ($queued >= $max || AiUsage::available('reading') < AcquireRetryReads::READ_USD) {
                break;
            }
            if (! self::dispatch($document)) {
                break;
            }
            $queued++;
        }

        return $queued;
    }

    /**
     * What waits to be read on its own: documents not read yet (new) or waiting for the cap (waiting_budget) whose
     * email's arrival says auto_read, received in the last 60 days, oldest first. An email whose own words aren't worth
     * reading (a short note with a PO attached: its attachment is read) isn't waiting.
     *
     * @return Collection<int, Document>
     */
    public static function waitingDocuments(?string $status = null): Collection
    {
        $tops = DocumentArrival::query()->where('auto_read', true)->where('observed_at', '>=', now()->subDays(self::DAYS + 1))
            ->pluck('document_id')->unique()->values();
        if ($tops->isEmpty()) {
            return collect();
        }
        $since = now()->subDays(self::DAYS);
        $out = collect();
        foreach ($tops->chunk(500) as $chunk) {
            $out = $out->concat(Document::query()
                ->where(fn ($q) => $q->whereIn('id', $chunk->all())->orWhereIn('parent_id', $chunk->all()))
                ->whereIn('status', $status !== null ? [$status] : ['new', ReadDocument::WAITING])
                ->where(fn ($q) => $q->whereNull('received_at')->orWhere('received_at', '>=', $since))
                ->get());
        }

        return $out->unique('id')
            ->filter(fn (Document $d) => ! InviteReader::isInviteDocument($d)) // read exactly, never with AI
            ->filter(fn (Document $d) => $d->kind !== 'email' || $d->status !== 'new' || DocumentIntake::worthReading($d, $d->source === 'gmail'))
            ->sortBy([fn (Document $a, Document $b) => [$a->received_at?->getTimestamp() ?? 0, $a->id] <=> [$b->received_at?->getTimestamp() ?? 0, $b->id]])
            ->values();
    }

    /**
     * Kept emails with something waiting only for the hourly allowance (not the cap), for Settings and Health: how many
     * emails, and when the oldest arrived. None while AI reading is off or not set up: nothing reads them on its own then.
     *
     * @return array{count:int, oldest:?CarbonImmutable}
     */
    public static function waiting(): array
    {
        $docs = self::on() ? self::waitingDocuments('new') : collect();
        if ($docs->isEmpty()) {
            return ['count' => 0, 'oldest' => null];
        }
        $tops = $docs->map(fn (Document $d) => $d->parent_id ?? $d->id)->unique()->values();
        $oldest = DocumentArrival::query()->whereIn('document_id', $tops->all())->where('auto_read', true)->min('observed_at');

        return ['count' => $tops->count(), 'oldest' => $oldest ? CarbonImmutable::parse($oldest) : null];
    }

    /** Whether work mail is read on its own at all: AI set up, and reading not Off. */
    public static function on(): bool
    {
        return AiConfig::ready() && Setting::get('ai_extraction') !== 'off';
    }

    private static function key(): string
    {
        return 'auto-reads:'.CarbonImmutable::now('Europe/London')->format('Y-m-d-H');
    }
}
