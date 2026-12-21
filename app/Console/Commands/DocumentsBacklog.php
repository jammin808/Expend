<?php

namespace App\Console\Commands;

use App\Domain\Ai\AiUsage;
use App\Domain\Audit\AuditLog;
use App\Domain\Calendar\InviteReader;
use App\Domain\Documents\DocumentIntake;
use App\Domain\Documents\NotRead;
use App\Domain\Gmail\AutoReads;
use App\Domain\Gmail\GmailScanner;
use App\Domain\Intel\Cycle\Steps\AcquireRetryReads;
use App\Domain\Quick\QuickEntries;
use App\Domain\Travel\TravelReader;
use App\Jobs\ReadDocument;
use App\Jobs\ReadTravelEmail;
use App\Models\CalendarInvite;
use App\Models\Document;
use App\Models\GmailMessage;
use App\Models\Setting;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Throwable;

/**
 * The mail Expend kept before it read work mail on its own (Dec 2026: about 900 emails and files never read), read a
 * little each day from a date you choose, newest first, and never past the AI budget new mail needs.
 *
 * Daily (scheduled, once documents_backlog_from is set and has come): queues up to PER_DAY reads on the "reads" queue,
 * work mail first (POs, bookings and offers kept by the work searches: Jobs\Opportunities and the job finder learn from
 * them, and still only propose), with the files of booking emails where the travel reader found no booking (a hotel's
 * events team can send a PO), then booking emails the travel reader hasn't read. Each read is counted at READ_USD, and
 * it queues none while the month's AI budget for reading has about RESERVE_USD or less left, for the mail that keeps
 * arriving (and the assistant): an estimate, as a long PDF costs more. Nothing while reading documents is off or AI
 * isn't set up. Only what was kept before the start date is the backlog: what arrives after is read the usual way.
 * When nothing is left it unsets the date and stops for good.
 *
 * --tidy, once, costs nothing: a booking email from a hotel or travel company kept by a work search (before Expend sent
 * those to the travel reader, or from a company added since: Veezu) goes to the travel reader, read now when that needs
 * no AI and otherwise left for the daily reads; and what needs no AI read is labelled so (NotRead): booking emails the
 * travel reader has read (and their files, when it found a booking), calendar files, and with --skip-from the senders
 * you say aren't work (--unskip-from takes that back).
 */
class DocumentsBacklog extends Command
{
    public const SETTING = 'documents_backlog_from';

    /** AI reads queued in one day, at most. */
    public const PER_DAY = 20;

    /** Left in the month's AI budget for reading, for new mail and the assistant: the backlog queues no read below it. */
    public const RESERVE_USD = 10.0;

    /** An image smaller than this that came with an email is a logo or a signature, not worth an AI read. */
    public const SMALL_IMAGE_BYTES = 200_000;

    /** Booking emails read without AI in one run, at most (each is a queued job). */
    private const FREE_PER_RUN = 500;

    protected $signature = 'ledger:documents-backlog
        {--tidy : Send travel mail to the travel reader and label what needs no AI read (costs nothing)}
        {--skip-from= : With --tidy, comma-separated sender domains that are not work (newsletters, offers)}
        {--unskip-from= : With --tidy, comma-separated sender domains labelled not work by mistake: read as usual again}
        {--start= : With --tidy, the date the daily reads begin (YYYY-MM-DD)}
        {--dry-run : Count only: change nothing and queue nothing}';

    protected $description = 'Read the mail kept before Expend read work mail on its own, a little each day';

    public function handle(): int
    {
        return $this->option('tidy') ? $this->tidy() : $this->daily();
    }

    /** The day's reads, once the start date has come. */
    private function daily(): int
    {
        $from = self::startsOn();
        if ($from === null) {
            $this->info('No backlog to read: no start date set.');

            return self::SUCCESS;
        }
        if (CarbonImmutable::today('Europe/London')->lt($from)) {
            $this->info('The backlog is read from '.$from->format('j M Y').'.');

            return self::SUCCESS;
        }
        if (! AutoReads::on()) {
            // Not counted as read either: the backlog waits, and is read once reading is on again.
            $this->info('Reading documents is off (or AI isn\'t set up): no backlog reads today.');

            return self::SUCCESS;
        }
        [$work, $travel] = [self::work($from), self::travel($from)];
        if ($work->isEmpty() && $travel->isEmpty()) {
            if (! $this->option('dry-run')) {
                Setting::put(self::SETTING, null);
                AuditLog::record('documents.backlog_done', 'documents', null, ['from' => $from->toDateString()], 'Every email and file kept before the start date has been read', 'system');
            }
            $this->info('The backlog is read: nothing left.');

            return self::SUCCESS;
        }
        $budget = AiUsage::available('reading') - self::RESERVE_USD;
        $queued = ['work' => 0, 'travel' => 0, 'travel_free' => 0];
        foreach ($work as $document) {
            if ($queued['work'] >= self::PER_DAY || $budget < AcquireRetryReads::READ_USD) {
                break;
            }
            $budget -= AcquireRetryReads::READ_USD;
            $queued['work']++;
            if (! $this->option('dry-run')) {
                $document->update(['status' => 'queued', 'error' => null]);
                ReadDocument::dispatch($document->id, null, true)->onQueue(QuickEntries::READ_QUEUE);
            }
        }
        foreach ($travel as $message) {
            // Once the day's reads are used, stop: each check opens the email, and --tidy read the free ones already.
            if ($queued['work'] + $queued['travel'] >= self::PER_DAY || $budget < AcquireRetryReads::READ_USD || $queued['travel_free'] >= self::FREE_PER_RUN) {
                break;
            }
            $paid = self::travelNeedsAi($message);
            $paid ? $queued['travel']++ : $queued['travel_free']++;
            $budget -= $paid ? AcquireRetryReads::READ_USD : 0;
            if (! $this->option('dry-run')) {
                ReadTravelEmail::dispatch($message->id)->onQueue(QuickEntries::READ_QUEUE);
            }
        }
        $left = ['work' => $work->count() - $queued['work'], 'travel' => $travel->count() - $queued['travel'] - $queued['travel_free']];
        if (! $this->option('dry-run') && array_sum($queued) > 0) {
            AuditLog::record('documents.backlog_read', 'documents', null, $queued + ['left' => $left],
                'The day\'s reads of the mail kept before '.$from->toDateString(), 'system');
        }
        $this->info(sprintf('Queued %d work and %d booking reads (%d more read without AI). Left: %d work, %d booking.%s',
            $queued['work'], $queued['travel'], $queued['travel_free'], $left['work'], $left['travel'],
            array_sum($queued) === 0 ? ' The month\'s AI budget for reading is down to its reserve: more tomorrow, or next month.' : ''));

        return self::SUCCESS;
    }

    /** Once: travel mail to the travel reader, and labels on what needs no AI read. Costs nothing. */
    private function tidy(): int
    {
        $dry = (bool) $this->option('dry-run');
        $start = $this->option('start');
        if ($start !== null && ! self::isDate((string) $start)) {
            $this->error('--start is a date: YYYY-MM-DD.');

            return self::INVALID;
        }
        $out = ['to_travel' => 0, 'read_free' => 0, 'travel_labelled' => 0, 'invites_labelled' => 0, 'not_work_labelled' => 0, 'not_work_unlabelled' => 0];

        // Booking emails from hotel and travel companies kept by a work search, never read (one read with AI as work
        // mail keeps that read, and isn't read again).
        $kept = GmailMessage::query()->whereIn('search', GmailScanner::JOB_SEARCHES)->where('status', 'stored')->whereNotNull('document_id')->with('document')->get();
        foreach ($kept as $message) {
            $search = GmailScanner::travelSearchFor($message->email_from);
            if ($search === null || ! $message->document || ! in_array($message->document->status, ['new', 'queued', ReadDocument::WAITING], true)) {
                continue;
            }
            $out['to_travel']++;
            $free = ! self::travelNeedsAi($message);
            $out['read_free'] += $free ? 1 : 0;
            if (! $dry) {
                $message->update(['search' => $search]);
                if ($free) {
                    ReadTravelEmail::dispatch($message->id)->onQueue(QuickEntries::READ_QUEUE);
                }
            }
        }

        // Booking emails the travel reader has read: labelled, with the files that came with a booking it found.
        $read = GmailMessage::query()->whereIn('search', ['hotels', 'travel'])->whereIn('status', ['read', 'no_booking'])->whereNotNull('document_id')->with('document')->get();
        foreach ($read as $message) {
            if ($message->document) {
                $withFiles = $message->status === 'read';
                $out['travel_labelled'] += $dry ? self::wouldLabel($message->document, $withFiles) : NotRead::travelEmail($message->document, $withFiles);
            }
        }

        // Calendar files read exactly.
        $invites = Document::query()->where('status', 'new')->where('kind', '!=', 'email')
            ->whereIn('id', CalendarInvite::query()->select('document_id'))->get();
        foreach ($invites as $document) {
            $out['invites_labelled'] += $dry ? 1 : (NotRead::mark($document, NotRead::INVITE) ? 1 : 0);
        }

        // Senders you say aren't work, and ones you take that back for.
        $domains = self::domains($this->option('skip-from'));
        $undo = self::domains($this->option('unskip-from'));
        if ($undo !== []) {
            $labelled = Document::query()->whereNull('parent_id')->where('status', NotRead::STATUS)->where('error', NotRead::NOT_WORK)
                ->whereNotNull('email_from')->get()->filter(fn (Document $d) => self::fromAny($d->email_from, $undo));
            foreach ($labelled as $email) {
                foreach ($email->children()->where('status', NotRead::STATUS)->where('error', NotRead::NOT_WORK)->get()->prepend($email) as $document) {
                    $out['not_work_unlabelled']++;
                    if (! $dry) {
                        $document->update(['status' => 'new', 'error' => null]);
                    }
                }
            }
        }
        if ($domains !== []) {
            $emails = Document::query()->whereNull('parent_id')->whereIn('status', ['new', 'queued'])->whereNotNull('email_from')->get()
                ->filter(fn (Document $d) => self::fromAny($d->email_from, $domains));
            foreach ($emails as $email) {
                foreach ($email->children()->whereIn('status', ['new', 'queued'])->get()->prepend($email) as $document) {
                    $out['not_work_labelled'] += $dry ? 1 : (NotRead::mark($document, NotRead::NOT_WORK) ? 1 : 0);
                }
            }
        }

        if (! $dry) {
            if ($start !== null) {
                Setting::put(self::SETTING, $start);
            }
            AuditLog::record('documents.tidied', 'documents', null, $out + ['skip_from' => $domains, 'unskip_from' => $undo, 'start' => $start],
                'Travel mail sent to the travel reader; what needs no AI read labelled so', $domains !== [] || $undo !== [] ? 'you' : 'system');
        }
        $from = $start !== null ? CarbonImmutable::parse($start, 'Europe/London')->startOfDay() : (self::startsOn() ?? CarbonImmutable::today('Europe/London'));
        $work = self::work($from);
        $travel = self::travel($from)->filter(fn (GmailMessage $m) => self::travelNeedsAi($m));
        $this->info(($dry ? '[dry run] ' : '').json_encode($out));
        $this->info(sprintf('Backlog from %s: %d work emails and files, %d booking emails that need AI (about $%.0f at $%.2f a read).',
            $from->toDateString(), $work->count(), $travel->count(), ($work->count() + $travel->count()) * AcquireRetryReads::READ_USD, AcquireRetryReads::READ_USD));

        return self::SUCCESS;
    }

    /** The day the daily reads begin, or null when none is set. */
    public static function startsOn(): ?CarbonImmutable
    {
        $from = Setting::get(self::SETTING);

        return is_string($from) && $from !== '' ? CarbonImmutable::parse($from, 'Europe/London')->startOfDay() : null;
    }

    /**
     * Work mail kept before $from and never read: the emails a work search kept and the files that came with them,
     * newest first. Not a calendar file (read exactly), a small image (a logo), or an email whose words aren't worth
     * reading (a short note around a PO: the PO itself is read).
     *
     * @return Collection<int, Document>
     */
    public static function work(CarbonImmutable $from): Collection
    {
        $emails = GmailMessage::query()->whereIn('search', GmailScanner::JOB_SEARCHES)->whereNotNull('document_id')
            ->where('created_at', '<', $from->utc())->pluck('document_id');
        $out = collect();
        foreach ($emails->chunk(500) as $chunk) {
            $out = $out->concat(Document::query()->with('parent')
                ->where(fn ($q) => $q->whereIn('id', $chunk->all())->orWhereIn('parent_id', $chunk->all()))
                ->whereIn('status', ['new', ReadDocument::WAITING])->get());
        }

        // The PDFs that came with a booking email where the travel reader found no booking: a hotel's events team can send
        // a PO (the email itself is read, and labelled).
        $noBooking = GmailMessage::query()->whereIn('search', ['hotels', 'travel'])->where('status', 'no_booking')->whereNotNull('document_id')
            ->where('created_at', '<', $from->utc())->pluck('document_id');
        foreach ($noBooking->chunk(500) as $chunk) {
            $out = $out->concat(Document::query()->with('parent')->whereIn('parent_id', $chunk->all())
                ->whereIn('status', ['new', ReadDocument::WAITING])->where('mime', 'application/pdf')->get());
        }

        return $out->unique('id')
            ->reject(fn (Document $d) => InviteReader::isInviteDocument($d))
            ->reject(fn (Document $d) => $d->parent_id !== null && str_starts_with((string) $d->mime, 'image/') && $d->size < self::SMALL_IMAGE_BYTES)
            ->reject(fn (Document $d) => $d->kind === 'email' && ! DocumentIntake::worthReading($d, true))
            ->sortByDesc(fn (Document $d) => [($d->received_at ?? $d->parent?->received_at)?->getTimestamp() ?? 0, $d->id])
            ->values();
    }

    /**
     * Booking emails kept before $from that the travel reader has never read (sent to it by --tidy, or kept before it
     * read them), newest first.
     *
     * @return Collection<int, GmailMessage>
     */
    public static function travel(CarbonImmutable $from): Collection
    {
        return GmailMessage::query()->whereIn('search', ['hotels', 'travel'])->where('status', 'stored')->whereNotNull('document_id')
            ->where('created_at', '<', $from->utc())->with('document')->orderByDesc('sent_at')->orderByDesc('id')->get()
            ->filter(fn (GmailMessage $m) => $m->document !== null && $m->document->status !== NotRead::STATUS)->values(); // not one you said isn't work
    }

    private static function travelNeedsAi(GmailMessage $message): bool
    {
        try {
            return TravelReader::needsAi($message->document);
        } catch (Throwable $e) {
            report($e);

            return true; // can't tell: counted as a paid read
        }
    }

    /** @param list<string> $domains */
    private static function fromAny(?string $from, array $domains): bool
    {
        if (! preg_match('/@([a-z0-9.-]+)/i', (string) $from, $m)) {
            return false;
        }
        $domain = strtolower(rtrim($m[1], '.'));
        foreach ($domains as $d) {
            if ($domain === $d || str_ends_with($domain, '.'.$d)) {
                return true;
            }
        }

        return false;
    }

    private static function wouldLabel(Document $email, bool $withFiles): int
    {
        return (in_array($email->status, ['new', 'queued'], true) ? 1 : 0) + ($withFiles ? $email->children()->whereIn('status', ['new', 'queued'])->count() : 0);
    }

    /** @return list<string> */
    private static function domains(mixed $option): array
    {
        return array_values(array_filter(array_map(fn ($d) => strtolower(trim($d)), explode(',', (string) $option))));
    }

    /** A real date written YYYY-MM-DD (not 2027-02-30). */
    private static function isDate(string $value): bool
    {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }
}
