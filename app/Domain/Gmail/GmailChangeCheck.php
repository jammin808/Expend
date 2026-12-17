<?php

namespace App\Domain\Gmail;

use App\Domain\Google\GmailQuota;
use App\Domain\Google\GoogleAuth;
use App\Domain\Google\GoogleError;
use App\Domain\Invoices\InvoiceEmails;
use App\Domain\Invoices\MailEvents;
use App\Domain\Jobs\PoFound;
use App\Domain\Jobs\PoRequests;
use App\Domain\Jobs\PoSearch;
use App\Domain\Quick\QuickEntries;
use App\Domain\Telegram\Telegram;
use App\Jobs\CheckGmail;
use App\Jobs\GatherFromGmail;
use App\Models\GmailMessage;
use App\Models\MailCheck;
use App\Models\Setting;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Queue\SyncQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Throwable;

/**
 * The hourly Gmail check (Stage M, M1): what's new in Gmail since the last run, from Gmail's change log (history), or
 * the last 14 days when there's no point to start from. Each new email is judged by its headers and labels (and, when
 * those say nothing about work but it may carry a file, its attachment names) only (MailSieve); work mail is fetched
 * and kept (GmailScanner::store, search "check"), the rest is only counted. A run keeps to 50 seconds, Telegram
 * included, and to 3,500 of Gmail's quota units (GmailQuota: Gmail allows 6,000 a minute): what it can't finish waits
 * on a list (gmail_check_backlog) or behind the cursor, and a follow-up run is queued two minutes later, at most five
 * in a row. Once Gmail says "slow down", the run makes no other Gmail call.
 *
 * The cursor (gmail_history_id) only moves past changes that were fully looked at, so a run cut short (Gmail busy, the
 * deadline, the worker stopped) never loses an email, and the gmail_messages unique id means none is kept twice.
 */
final class GmailChangeCheck
{
    /** A run never holds the worker longer: the minute worker also handles Telegram presses. */
    public const DEADLINE_SECONDS = 50;

    /** Keeping (fetching whole emails) stops then, leaving time for the later steps. */
    public const KEEP_UNTIL_SECONDS = 30;

    /** Gmail quota units a run may spend at most (GoogleAuth::within). */
    public const RUN_UNITS = GmailQuota::CHECK_UNITS;

    /** Units kept back for the later steps (conversations, PO request drafts, the label): finding and keeping stop first. */
    public const LATER_UNITS = 1000;

    /** A whole email (format raw): what keeping one costs. */
    private const KEEP_COST = 60;

    /** The most one new email costs to judge: its headers (20), then its parts when they may hold a file (60). */
    private const JUDGE_COST = 80;

    public const PAGES = 5;

    public const PAGE_SIZE = 100;

    /** Emails fetched and kept in one run. */
    public const KEEP_PER_RUN = 15;

    /** The waiting list's longest: reading the change log stops there until it drains. */
    public const BACKLOG_MAX = 200;

    /** With no cursor (first run, or Gmail no longer keeps the changes since it), the check looks back this far. */
    public const FALLBACK_DAYS = 14;

    public const FALLBACK_PAGES = 3;

    public const FALLBACK_QUERY = 'newer_than:14d -in:sent -in:drafts -in:chats -in:spam -in:trash';

    public const FOLLOW_UPS = 5;

    /** The catch-up of replies and remittances stops this many seconds before the deadline: the steps after it need them. */
    private const AFTER_CATCH_UP_SECONDS = 16;

    /** Seconds before a follow-up run. */
    public const FOLLOW_UP_DELAY = 120;

    public const STALE_RUNNING_MINUTES = 10;

    public const KEEP_ROWS_DAYS = 90;

    public const LOCK = 'gmail-check';

    public const LOCK_SECONDS = 300;

    /** Where a look-back cut short carries on from: {h, token, offset, pages}. Lost with the cache, it starts again. */
    public const FALLBACK_KEY = 'gmail-check:fallback';

    /**
     * Labels that drop a message without judging it. Gmail's change log usually gives only a message's id and
     * conversation (users.history.list), so these mostly come from its headers read (meta).
     */
    public const DROP_LABELS = ['SENT' => 'sent', 'DRAFT' => 'sent', 'SPAM' => 'spam', 'TRASH' => 'spam', 'CHAT' => 'spam'];

    /** What the owner reads for each later step that went wrong (Settings' check line). */
    public const STEP_WORDS = [
        'conversations' => 'booking conversations',
        'po_requests' => 'PO request drafts',
        'mail_events' => 'replies and remittances',
        'po_searches' => 'PO searches',
        'reads' => 'reading emails',
        'needs_you' => 'the Expend/Needs you label',
        'po_found' => '“PO found” messages',
    ];

    private CarbonImmutable $started;

    private MailCheck $row;

    private ?MailSieve $sieve = null;

    /** @var list<array{id:string, reason:string, check:?int}> */
    private array $backlog = [];

    /** @var array<string, true> ids on the waiting list or looked at this run */
    private array $known = [];

    /** @var array<string, int> */
    private array $skippedBy = [];

    private int $seen = 0;

    private int $kept = 0;

    private int $fetched = 0;

    /** Jobs whose PO search was queued (M3), and conversations fetched (M4). */
    private int $poJobs = 0;

    private int $threads = 0;

    /** Messages that got "Expend/Needs you", and that lost it (M8). */
    private int $labelled = 0;

    private int $unlabelled = 0;

    private ?string $mode = null;

    private ?string $historyTo = null;

    private bool $workLeft = false;

    private bool $partial = false;

    private bool $blind = false;

    private bool $failed = false;

    /** Whether every Gmail call in the run worked. */
    private bool $gmailWorked = true;

    /** @var list<string> */
    private array $errors = [];

    /** @var array<string, list<string>> a later step's trouble: its words => the steps it stopped */
    private array $stepErrors = [];

    public function __construct(private GmailScanner $scanner) {}

    /** One run. Null when another run is going (nothing is done then). */
    public function run(string $trigger, int $round = 0): ?MailCheck
    {
        $lock = Cache::lock(self::LOCK, self::LOCK_SECONDS);
        if (! $lock->get()) {
            return null;
        }
        try {
            $this->started = CarbonImmutable::now();
            MailCheck::query()->where('status', 'running')->where('started_at', '<', $this->started->subMinutes(self::STALE_RUNNING_MINUTES))
                ->update(['status' => 'failed', 'error' => 'Stopped before it finished', 'finished_at' => $this->started]);
            $this->row = MailCheck::query()->create([
                'trigger' => in_array($trigger, MailCheck::TRIGGERS, true) ? $trigger : 'hourly', 'status' => 'running', 'started_at' => $this->started,
            ]);

            // No Gmail or Telegram call waits past the run's 50 seconds (a hung Gmail call fails as "Gmail didn't
            // answer"; nothing is lost; a Telegram message not sent waits for the next run), so the job never reaches its
            // 90-second timeout. And the run spends at most its share of Gmail's quota.
            return Telegram::within($this->started->addSeconds(self::DEADLINE_SECONDS), function () use ($trigger, $round) {
                if (! GmailClient::connected()) {
                    return $this->finish($round, 'Gmail isn’t connected');
                }
                if (! GoogleAuth::has(GmailClient::SCOPE) && ! GoogleAuth::has(GmailClient::READONLY)) {
                    return $this->finish($round, 'Gmail permission missing');
                }
                GoogleAuth::within($this->started->addSeconds(self::DEADLINE_SECONDS), function () use ($trigger) {
                    $this->backlog = self::backlog();
                    foreach ($this->backlog as $item) {
                        $this->known[$item['id']] = true;
                    }
                    try {
                        $this->keep();
                        $this->find();
                        $this->keep();
                    } catch (Throwable $e) {
                        $this->failure($e);
                    }
                    $this->laterSteps($trigger);
                }, self::RUN_UNITS);

                return $this->finish($round);
            });
        } finally {
            $lock->release();
        }
    }

    /**
     * What Settings shows: whether a run is going, and the last finished one. reconnected_at is when Gmail was connected
     * again after that check ended: its failure is from before, so the card doesn't still say Gmail turned Expend away.
     *
     * @return array{running:bool, last:?array{at:string, status:string, mode:?string, seen:int, kept:int, skipped:int, error:?string}, waiting:int, reconnected_at:?string}
     */
    public static function summary(): array
    {
        $last = MailCheck::query()->where('status', '!=', 'running')->latest('started_at')->latest('id')->first();
        $ended = $last ? ($last->finished_at ?? $last->started_at) : null;
        $connected = Setting::get('gmail_connected_at');
        $connected = is_string($connected) && $connected !== '' ? CarbonImmutable::parse($connected) : null;

        return [
            'running' => self::running(),
            'last' => $last ? [
                'at' => $ended?->toIso8601String() ?? '', 'status' => $last->status, 'mode' => $last->mode,
                'seen' => (int) $last->seen, 'kept' => (int) $last->kept, 'skipped' => (int) $last->skipped, 'error' => $last->error,
            ] : null,
            'waiting' => count(self::backlog()),
            'reconnected_at' => $ended !== null && $connected !== null && $connected->gt($ended) ? $connected->toIso8601String() : null,
        ];
    }

    /** Whether a run started in the last 10 minutes is still going. */
    public static function running(): bool
    {
        return MailCheck::query()->where('status', 'running')->where('started_at', '>=', now()->subMinutes(self::STALE_RUNNING_MINUTES))->exists();
    }

    /** @return list<array{id:string, reason:string, check:?int}> the kept emails waiting to be fetched, oldest first */
    public static function backlog(): array
    {
        $out = [];
        foreach ((array) Setting::get('gmail_check_backlog') as $item) {
            if (is_array($item) && is_string($item['id'] ?? null) && $item['id'] !== '') {
                $out[] = ['id' => $item['id'], 'reason' => (string) ($item['reason'] ?? 'check'), 'check' => isset($item['check']) ? (int) $item['check'] : null];
            }
        }

        return $out;
    }

    /** Seconds since the run started. */
    private function elapsed(): float
    {
        return abs((float) $this->started->diffInSeconds(CarbonImmutable::now()));
    }

    /** Steps 4 and 6: fetch and keep waiting emails, oldest first, up to 15 in the run and never after 30 seconds. */
    private function keep(): void
    {
        while ($this->backlog !== []) {
            if ($this->fetched >= self::KEEP_PER_RUN || $this->elapsed() >= self::KEEP_UNTIL_SECONDS || ! $this->units(self::KEEP_COST)) {
                $this->workLeft = true;

                return;
            }
            $item = $this->backlog[0];
            $this->fetched++;
            // Kept, already kept, or failed and logged: off the list. Gmail busy or unreadable: thrown, so it stays.
            $this->scanner->store($item['id'], 'check', $item['reason'], $this->row->id);
            array_shift($this->backlog);
            $this->saveBacklog();
        }
    }

    /** Step 5: what's new since the cursor, or the last 14 days without one. */
    private function find(): void
    {
        $cursor = Setting::get('gmail_history_id');
        if ($cursor === null || $cursor === '') {
            $this->fallback();

            return;
        }
        try {
            $this->history((string) $cursor);
        } catch (GoogleError $e) {
            if ($e->status !== 404) {
                throw $e;
            }
            // Gmail no longer keeps the changes since the cursor: look back 14 days instead, in this run.
            Setting::put('gmail_history_id', null);
            Cache::forget(self::FALLBACK_KEY);
            $this->fallback();
        }
    }

    /** The change log from the cursor: up to five pages, oldest first; the cursor moves only past what was looked at. */
    private function history(string $cursor): void
    {
        $this->mode = 'history';
        $this->row->update(['mode' => 'history', 'history_from' => $cursor]);
        $safe = $cursor;
        $token = null;
        $pages = 0;
        try {
            while (true) {
                if ($pages >= self::PAGES || ! $this->roomToFind()) {
                    $this->workLeft = true;

                    return;
                }
                $page = GmailClient::history($cursor, $token);
                $pages++;
                // A message deleted later in the same page (a draft saved again, a message deleted for good) is never
                // fetched: Gmail logs every draft save as a new message and deletes the one before.
                $deleted = [];
                foreach ($page['records'] as $record) {
                    foreach ($record['deleted'] ?? [] as $id) {
                        $deleted[$id] = true;
                    }
                }
                foreach ($page['records'] as $record) {
                    if (! $this->roomToFind()) {
                        $this->workLeft = true;

                        return;
                    }
                    foreach ($record['messages'] as $message) {
                        if (! isset($deleted[(string) ($message['id'] ?? '')])) {
                            $this->consider($message);
                        }
                    }
                    $safe = (string) $record['id'];
                }
                if (! $page['next']) {
                    $safe = $page['historyId'] !== '' ? $page['historyId'] : $safe;

                    return;
                }
                $token = $page['next'];
            }
        } finally {
            $this->saveBacklog();
            if ($safe !== $cursor) {
                Setting::put('gmail_history_id', $safe);
            }
            $this->historyTo = $safe;
        }
    }

    /**
     * No cursor: the last 14 days by search (metadata only), then the cursor is Gmail's point taken before the search,
     * so nothing between is missed. A look-back cut short carries on in the next run.
     */
    private function fallback(): void
    {
        $this->mode = 'search';
        // The look-back skips mail already kept (by a job's search, or by the release before this one, which kept a
        // client's mail but had no replies or remittances, or before a rollback emptied them): its replies and
        // remittances are found by the catch-up, in the later steps of this run and the next ones until it's done.
        Setting::put(MailEvents::CATCH_UP, true);
        $progress = Cache::get(self::FALLBACK_KEY);
        if (! is_array($progress) || ! is_string($progress['h'] ?? null) || $progress['h'] === '') {
            $progress = ['h' => GmailClient::profile()['historyId'], 'token' => null, 'offset' => 0, 'pages' => 0];
        }
        $this->row->update(['mode' => 'search']);
        $done = false;
        try {
            while ($progress['pages'] < self::FALLBACK_PAGES) {
                if (! $this->roomToFind()) {
                    $this->workLeft = true;

                    return;
                }
                $page = GmailClient::search(self::FALLBACK_QUERY, $progress['token'], self::PAGE_SIZE);
                foreach (array_slice($page['ids'], (int) $progress['offset']) as $id) {
                    if (! $this->roomToFind()) {
                        $this->workLeft = true;

                        return;
                    }
                    $this->consider(['id' => (string) $id]);
                    $progress['offset']++;
                }
                $progress = ['h' => $progress['h'], 'token' => $page['next'], 'offset' => 0, 'pages' => $progress['pages'] + 1];
                if (! $page['next']) {
                    break;
                }
            }
            $done = true;
        } finally {
            $this->saveBacklog();
            if ($done) {
                Setting::put('gmail_history_id', $progress['h']);
                Cache::forget(self::FALLBACK_KEY);
                $this->historyTo = $progress['h'];
            } else {
                Cache::put(self::FALLBACK_KEY, $progress, now()->addHours(6));
            }
        }
    }

    /**
     * Whether there's time, room on the waiting list and Gmail quota left to look at more: judging one more email may
     * cost 80 units, and the emails still to keep this run and the later steps keep theirs.
     */
    private function roomToFind(): bool
    {
        return $this->elapsed() < self::DEADLINE_SECONDS && count($this->backlog) < self::BACKLOG_MAX
            && $this->units(self::JUDGE_COST + max(0, self::KEEP_PER_RUN - $this->fetched) * self::KEEP_COST);
    }

    /**
     * Whether the run can spend $cost more Gmail units and still leave the later steps theirs. Not once Gmail has said
     * "slow down": what's left waits for the next run.
     */
    private function units(int $cost): bool
    {
        $left = GoogleAuth::unitsLeft();
        $ok = ! GoogleAuth::slowed() && ($left === null || $left >= $cost + self::LATER_UNITS);
        if (! $ok) {
            $this->workLeft = true;
        }

        return $ok;
    }

    /** One new message: dropped by its labels, already kept, or judged by its headers and kept or counted. */
    private function consider(array $message): void
    {
        $id = (string) ($message['id'] ?? '');
        if ($id === '' || isset($this->known[$id])) {
            return;
        }
        $this->known[$id] = true;
        foreach ((array) ($message['labelIds'] ?? []) as $label) {
            if (isset(self::DROP_LABELS[$label])) {
                // Your own sent mail and drafts (Gmail logs every draft save) aren't new email: not counted at all.
                if (self::DROP_LABELS[$label] !== 'sent') {
                    $this->skip(self::DROP_LABELS[$label]);
                }

                return;
            }
        }
        if (GmailMessage::query()->where('message_id', $id)->exists()) {
            return; // already kept (or tried) by another search
        }
        $meta = $this->meta($id, false);
        if ($meta === null) {
            return; // deleted before Expend looked (a draft saved again): never seen, so not counted
        }
        $verdict = $this->sieve()->reason($meta);
        // Its headers only (20 units): when they say nothing about work but the email may carry a file (a PDF, an
        // invitation), its parts' names and types are read too (60 more) and it's judged again.
        if (! $verdict['keep'] && in_array($verdict['reason'], ['promotions', 'not_work'], true) && MailSieve::mayHoldFiles($meta)) {
            $meta = $this->meta($id, true);
            if ($meta === null) {
                return;
            }
            $verdict = $this->sieve()->reason($meta);
        }
        if (! $verdict['keep']) {
            if ($verdict['reason'] !== 'sent') {
                $this->skip($verdict['reason']);
            }

            return;
        }
        $this->seen++;
        $this->kept++;
        $this->backlog[] = ['id' => $id, 'reason' => $verdict['reason'], 'check' => $this->row->id];
    }

    /** GmailClient::meta(), or null when the email has gone from Gmail since (404). Any other failure is thrown. */
    private function meta(string $id, bool $parts): ?array
    {
        try {
            return GmailClient::meta($id, $parts);
        } catch (GoogleError $e) {
            if ($e->status === 404) {
                return null;
            }
            unset($this->known[$id]);
            throw $e;
        } catch (Throwable $e) {
            unset($this->known[$id]);
            throw $e;
        }
    }

    private function skip(string $reason): void
    {
        $this->seen++;
        $this->skippedBy[$reason] = ($this->skippedBy[$reason] ?? 0) + 1;
    }

    private function sieve(): MailSieve
    {
        return $this->sieve ??= MailSieve::forRun();
    }

    /**
     * Saved whole, never cut: the cursor has already moved past every email on it. It can run a few over BACKLOG_MAX
     * (the room is looked at before each change-log record, and one record can hold several emails); reading the change
     * log then stops until it drains.
     */
    private function saveBacklog(): void
    {
        Setting::put('gmail_check_backlog', array_values($this->backlog));
    }

    /**
     * A Gmail failure that may pass makes the run partial; one that means Gmail can't be read makes it blind. The run
     * keeping to its own share of Gmail's quota isn't a failure: the rest simply waits.
     */
    private function failure(Throwable $e): void
    {
        $gmail = $e instanceof GoogleError || $e instanceof ConnectionException;
        if (self::shareUsed($e)) {
            $this->workLeft = true;

            return;
        }
        if ($gmail) {
            $this->gmailWorked = false;
        }
        if ($gmail && InvoiceEmails::transient($e)) {
            $this->partial = true;
            $this->workLeft = true;
            $this->errors[] = self::words($e);
        } elseif ($e instanceof GoogleError && InvoiceEmails::isBlind($e)) {
            $this->blind = true;
            $this->errors[] = self::words($e);
            if ($e->reason !== 'invalid_grant') {
                InvoiceEmails::markBlind(InvoiceEmails::why($e)); // invalid_grant: GoogleAuth has said so already
            }
        } else {
            report($e);
            $this->failed = true;
            $this->errors[] = self::words($e);
        }
    }

    /**
     * What went wrong, in the owner's words, for Settings' check line (mail_checks.error): never a code's own text (that
     * is in the log). Gmail refusing access keeps Gmail's own words, which say what to do.
     */
    public static function words(Throwable $e): string
    {
        return match (true) {
            $e instanceof ConnectionException => 'Gmail didn’t answer',
            $e instanceof GoogleError && $e->rateLimited => 'Gmail asked Expend to slow down',
            $e instanceof GoogleError && $e->status >= 500 => 'Gmail had a problem at its end',
            $e instanceof GoogleError => InvoiceEmails::why($e),
            default => 'Expend hit a problem of its own',
        };
    }

    /** The run kept to its own share of Gmail's quota (GoogleAuth::within): not a failure. */
    private static function shareUsed(Throwable $e): bool
    {
        return $e instanceof GoogleError && $e->reason === 'expendShareUsed';
    }

    /**
     * Steps 7 to 11: each in its own try/catch (a failure is reported and noted, never stops the next), and each skipped
     * when the run has too little time left for it.
     */
    private function laterSteps(string $trigger): void
    {
        foreach ($this->steps($trigger) as $name => [$seconds, $step, $gmail]) {
            // Too little time left, or (for a step that calls Gmail) Gmail has said "slow down": next run.
            if ($this->elapsed() > self::DEADLINE_SECONDS - $seconds || ($gmail && GoogleAuth::slowed())) {
                $this->workLeft = true;

                continue;
            }
            try {
                $step();
            } catch (Throwable $e) {
                if (self::shareUsed($e)) {
                    $this->workLeft = true;

                    continue;
                }
                $google = $e instanceof GoogleError || $e instanceof ConnectionException;
                if ($google) {
                    $this->gmailWorked = false;
                }
                if ($google && InvoiceEmails::transient($e)) {
                    $this->workLeft = true; // it may pass: not a fault to log
                } else {
                    report($e);
                }
                $this->stepErrors[self::words($e)][] = self::STEP_WORDS[$name] ?? $name;
            }
        }
    }

    /**
     * What went wrong, each trouble once: the check's own words, then a later step's with the steps it stopped named
     * ("Gmail had a problem at its end (PO searches, reading emails)"), unless the check itself already said the same.
     */
    private function errorWords(): ?string
    {
        $out = [];
        foreach ($this->errors as $words) {
            $out[$words] = $words;
        }
        foreach ($this->stepErrors as $words => $steps) {
            $out[$words] ??= $words.' ('.implode(', ', array_values(array_unique($steps))).')';
        }

        return $out === [] ? null : Str::limit(implode('; ', $out), 490);
    }

    /**
     * The later steps, in order, with the seconds each needs at least and whether it calls Gmail: M4's conversation
     * fetch, M10's PO request checks, M9's sweep, M3's PO searches, M2's waiting reads, M8's label, M6's "PO found" and
     * M7's Gmail health. "PO found" needs the time one Telegram message may take inside the run (Telegram::within).
     *
     * @return array<string, array{0:int, 1:callable():void, 2:bool}>
     */
    private function steps(string $trigger): array
    {
        $check = (int) $this->row->id;

        return [
            // M4: the rest of the job's conversations (up to 3), kept and proposed, never linked.
            'conversations' => [12, function () use ($check) {
                $this->threads += app(ConversationFetch::class)->run(ConversationFetch::PER_RUN, $check, $this->started->addSeconds(self::DEADLINE_SECONDS - 8));
            }, true],
            // M10: the PO requests in your drafts: still there, sent by you from Gmail, or deleted; one Gmail didn't
            // answer for is found and adopted (never a second draft).
            'po_requests' => [3, fn () => app(PoRequests::class)->checkAll(), true],
            // M9: replies and remittances whose invoice has since been paid, closed or voided are closed; after a look-back,
            // the mail kept before (with no event) is caught up, leaving time for the steps after it (the rest: next run).
            'mail_events' => [1, function () {
                MailEvents::sweep();
                if (Setting::get(MailEvents::CATCH_UP)) {
                    if (MailEvents::catchUp(self::FALLBACK_DAYS, $this->started->addSeconds(self::DEADLINE_SECONDS - self::AFTER_CATCH_UP_SECONDS))) {
                        Setting::put(MailEvents::CATCH_UP, false);
                    } else {
                        $this->workLeft = true;
                    }
                }
            }, false],
            // M3: the PO searches run in their own jobs on the reads queue; the check only queues them, a minute apart
            // (each spends up to 2,000 of Gmail's 6,000 units a minute, and the check its own). Check now doesn't wait
            // for a job's 6 hours.
            'po_searches' => [2, function () use ($trigger, $check) {
                foreach (PoSearch::wanted(PoSearch::JOBS_PER_CHECK, $trigger === 'button')->values() as $i => $job) {
                    GatherFromGmail::dispatch($job->id, $check)->onQueue(QuickEntries::READ_QUEUE)->delay(($i + 1) * PoSearch::SPACING_SECONDS);
                    $this->poJobs++;
                }
            }, false],
            // M2: kept work mail still waiting to be read, within the hourly allowance and the AI cap.
            'reads' => [2, fn () => AutoReads::drain(), false],
            // M8: "Expend/Needs you" on the emails behind open to-do items, off what's been dealt with.
            'needs_you' => [3, function () {
                $done = app(NeedsYouLabel::class)->sync();
                $this->labelled += $done['added'];
                $this->unlabelled += $done['removed'];
            }, true],
            // M6: "PO found" on Telegram (quiet hours respected), while there's time for a message.
            'po_found' => [Telegram::LEAST_SECONDS + 2, fn () => app(PoFound::class)->sweep(), false],
            // M7 (Gmail health): told in finish(), once it's known whether this run could see Gmail.
        ];
    }

    /** Step 12 and 13: the row's counts and how it ended; "can't see Gmail" ends when every call worked; a follow-up. */
    private function finish(int $round, ?string $gate = null): MailCheck
    {
        if ($gate !== null) {
            $this->blind = true;
            $this->errors[] = $gate;
        }
        $status = match (true) {
            $this->blind => 'blind',
            $this->failed => 'failed',
            $this->partial || $this->workLeft => 'partial',
            default => 'done',
        };
        $skipped = array_sum($this->skippedBy);
        $this->row->update([
            'status' => $status, 'mode' => $this->mode, 'history_to' => $this->historyTo,
            'seen' => $this->seen, 'kept' => $this->kept, 'skipped' => $skipped, 'skipped_by' => $this->skippedBy ?: null,
            'po_jobs' => $this->poJobs, 'threads' => $this->threads, 'labelled' => $this->labelled, 'unlabelled' => $this->unlabelled,
            'error' => $this->errorWords(),
            'finished_at' => CarbonImmutable::now(),
        ]);
        // Only what this run can vouch for: reading Gmail worked. An invoice left in drafts that Expend can't check (a
        // read-only connection) keeps "can't see Gmail" set by the invoice check, so the nudges still hold back "not sent".
        if ($gate === null && $this->gmailWorked && ! $this->blind && ! InvoiceEmails::draftsUnchecked()) {
            InvoiceEmails::clearBlind();
        }
        // M7: "Expend can't see your Gmail" on Telegram, once per episode and outside quiet hours. After the line above,
        // so a run that worked never says it, and also after a gate (Google ended the connection: no later steps ran).
        // Within the run's time (Telegram::within): not sent now, it's sent by the next run.
        try {
            GmailHealth::tellOnce();
        } catch (Throwable $e) {
            report($e);
        }
        MailCheck::query()->where('started_at', '<', now()->subDays(self::KEEP_ROWS_DAYS))->delete();

        if ($this->workLeft && ! $this->blind && $round < self::FOLLOW_UPS && ! (Queue::connection() instanceof SyncQueue)) {
            CheckGmail::dispatch('more', $round + 1)->delay(self::FOLLOW_UP_DELAY);
        }

        return $this->row->refresh();
    }
}
