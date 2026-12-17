<?php

namespace App\Domain\Jobs;

use App\Domain\Clients\ClientDomains;
use App\Domain\Gmail\GmailClient;
use App\Domain\Gmail\GmailScanner;
use App\Domain\Google\GoogleAuth;
use App\Jobs\GatherFromGmail;
use App\Models\Invoice;
use App\Models\WorkJob;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Looking for a job's PO in Gmail (Stage M, M3), in three passes, until a PO links or you say it needs none: first the
 * exact PO number; then "PO", "purchase order" or "order number" from the client's domains (or a free-mail contact's
 * whole address); then the job's own search (client, venue, PO number or title around its dates). Never Sent mail,
 * drafts, chats or spam.
 *
 * Linking is unchanged (JobGatherer::documents): only the firm rules link (the job's PO number in the text, or one of
 * its dates with its client, exact venue, postcode or whole title); anything else is a possible find with "Not this",
 * and a rejection sticks. Nothing links on what the AI read alone.
 *
 * A run keeps to 45 seconds and to its share of Gmail's quota (GmailQuota::SEARCH_UNITS, set by GatherFromGmail), and
 * stops once Gmail says "slow down": one cut short (or failed) keeps the passes it finished (gather_state.po_passes)
 * and the next run carries on from the first one not finished (emails kept already aren't fetched again). A round of
 * passes ends with gather_state.po_search_at; the hourly check looks again 6 hours later at the soonest (Check now
 * doesn't wait).
 */
final class PoSearch
{
    public const PASSES = ['po_number', 'client_po', 'broad'];

    /** A run's time budget (the queued job's own limit is 90 s). */
    public const BUDGET_SECONDS = 45;

    /** Jobs whose search one Gmail check queues at most. */
    public const JOBS_PER_CHECK = 8;

    /** Hours between rounds of passes for one job, unless you press Check now. */
    public const SPACING_HOURS = 6;

    /** Seconds between the searches one Gmail check queues: each spends up to 2,000 of Gmail's 6,000 units a minute. */
    public const SPACING_SECONDS = 60;

    /** Jobs looked at: ended up to 120 days ago, starting within 180 days. */
    public const PAST_DAYS = 120;

    public const AHEAD_DAYS = 180;

    /** What fetching one more email needs at least: its quota units (format raw), and seconds left. */
    private const FETCH_UNITS = 65;

    private const FETCH_SECONDS = 5;

    /** Emails fetched per pass, at most. */
    public const MAX = ['po_number' => 20, 'client_po' => 20, 'broad' => 40];

    /** Gmail's own mail that's never a client's PO. */
    public const NOT = '-in:sent -in:drafts -in:chats -in:spam';

    /** The most domains and addresses in the client pass's from:(…). */
    public const MAX_SENDERS = 10;

    private CarbonImmutable $started;

    public function __construct(private GmailScanner $scanner, private JobGatherer $gatherer) {}

    /**
     * The jobs that still want their PO looked for, at most $limit: upcoming ones first (soonest first), then done and
     * not invoiced, then the rest, each by the oldest search first. Unless $now (Check now), a job searched in the last
     * 6 hours waits.
     *
     * @return Collection<int, WorkJob>
     */
    public static function wanted(int $limit = 8, bool $now = false): Collection
    {
        $today = CarbonImmutable::today();
        $jobs = self::candidates()->get();
        $jobs = self::needing($jobs);
        if (! $now) {
            $jobs = $jobs->filter(fn (WorkJob $j) => ! self::searchedSince($j, CarbonImmutable::now()->subHours(self::SPACING_HOURS)));
        }

        return $jobs->sortBy(fn (WorkJob $j) => [
            $j->starts_on->greaterThanOrEqualTo($today) ? 0 : ($j->status === 'done' ? 1 : 2),
            $j->starts_on->greaterThanOrEqualTo($today) ? $j->starts_on->format('Y-m-d') : (string) (((array) $j->gather_state)['po_search_at'] ?? ''),
            $j->id,
        ])->take($limit)->values();
    }

    /** Whether a job is one whose PO is still looked for (whatever when it was last searched). */
    public static function inScope(WorkJob $job): bool
    {
        return self::needing(self::candidates()->whereKey($job->id)->get())->isNotEmpty();
    }

    /**
     * Look for one job's PO: the passes not finished in this round, in order, each kept email linked or proposed by the
     * job's gather; stops once a PO links.
     *
     * @return array{passes: list<string>, found: int, new: int, linked: bool, gathered: bool, done: bool}
     */
    public function run(WorkJob $job, ?int $checkId = null): array
    {
        $this->started = CarbonImmutable::now();
        $job = $job->fresh(['client']) ?? $job;
        $state = (array) ($job->gather_state ?? []);
        $finished = array_values(array_intersect(self::PASSES, (array) ($state['po_passes'] ?? [])));
        $out = ['passes' => [], 'found' => 0, 'new' => 0, 'linked' => self::hasPoDocument($job), 'gathered' => false, 'done' => false];
        try {
            return $this->passes($job, $finished, $out, $checkId);
        } catch (Throwable $e) {
            // Gmail busy or not answering part way: the passes finished are kept, and the next run carries on.
            $this->save($job, $finished, $out);

            throw $e;
        }
    }

    /**
     * @param  list<string>  $finished  the passes finished in this round (added to as each one finishes)
     * @param  array{passes: list<string>, found: int, new: int, linked: bool, gathered: bool, done: bool}  $out
     */
    private function passes(WorkJob $job, array &$finished, array &$out, ?int $checkId): array
    {
        foreach (self::PASSES as $pass) {
            if ($out['linked']) {
                break;
            }
            if (in_array($pass, $finished, true)) {
                continue;
            }
            if ($this->outOfTime()) {
                return $this->save($job, $finished, $out);
            }
            $query = self::query($job, $pass);
            $stored = 0;
            $cut = false;
            if ($query !== null) {
                $ids = GmailClient::search($query, null, self::MAX[$pass])['ids'];
                $out['found'] += count($ids);
                foreach ($ids as $id) {
                    if ($this->outOfTime()) {
                        $cut = true;
                        break;
                    }
                    if ($this->scanner->store((string) $id, 'po_search', $pass, $checkId) !== null) {
                        $stored++;
                    }
                }
            }
            $out['new'] += $stored;
            if ($stored > 0) {
                $this->gatherer->gather($job, false);
                $out['gathered'] = true;
                $out['linked'] = self::hasPoDocument($job);
            }
            if ($cut) {
                return $this->save($job, $finished, $out);
            }
            $finished[] = $pass;
            $out['passes'][] = $pass;
        }
        $out['done'] = true;

        return $this->save($job, $finished, $out);
    }

    /** One pass's Gmail search, or null when the pass has nothing to look for (no PO number, no client domains). */
    public static function query(WorkJob $job, string $pass): ?string
    {
        $after = $job->starts_on->copy()->subMonths(9)->format('Y/m/d');
        $before = $job->ends_on->copy()->addMonths(4)->format('Y/m/d');
        $window = "after:{$after} before:{$before} ".self::NOT;

        switch ($pass) {
            case 'po_number':
                $po = JobFinder::normalisePo($job->po_number);
                if ($po === null || strlen($po) < 4) {
                    return null;
                }

                return '"'.str_replace('"', '', trim((string) $job->po_number)).'" '.$window;
            case 'client_po':
                $senders = ClientDomains::forJob($job);
                $from = array_slice(array_values(array_unique([...$senders['domains'], ...$senders['addresses']])), 0, self::MAX_SENDERS);
                if ($from === []) {
                    return null;
                }

                return '("PO" OR "purchase order" OR "order number") from:('.implode(' OR ', $from).') '.$window;
            case 'broad':
                $query = GatherFromGmail::query($job);
                if ($query === null) {
                    return null;
                }
                foreach (explode(' ', self::NOT) as $part) {
                    if (! preg_match('/(^|\s)'.preg_quote($part, '/').'(\s|$)/', $query)) {
                        $query .= ' '.$part;
                    }
                }

                return $query;
        }

        return null;
    }

    /** Jobs not cancelled, needing a PO, within the window. */
    private static function candidates(): Builder
    {
        $today = CarbonImmutable::today();

        return WorkJob::query()->with('client')->where('status', '!=', 'cancelled')
            ->where(fn ($q) => $q->where('po_not_required', false)->orWhereNull('po_not_required'))
            ->where('ends_on', '>=', $today->subDays(self::PAST_DAYS)->format('Y-m-d'))
            ->where('starts_on', '<=', $today->addDays(self::AHEAD_DAYS)->format('Y-m-d'));
    }

    /**
     * Those with no PO document linked and no issued or paid invoice.
     *
     * @param  Collection<int, WorkJob>  $jobs
     * @return Collection<int, WorkJob>
     */
    private static function needing(Collection $jobs): Collection
    {
        if ($jobs->isEmpty()) {
            return $jobs;
        }
        $status = PoStatus::forJobs($jobs);
        $invoiced = Invoice::query()->whereIn('work_job_id', $jobs->pluck('id'))->whereIn('status', ['issued', 'paid'])->pluck('work_job_id')
            ->mapWithKeys(fn ($id) => [(int) $id => true]);

        return $jobs->filter(fn (WorkJob $j) => ($status[$j->id]['po']['document_id'] ?? null) === null && ! isset($invoiced[$j->id]))->values();
    }

    private static function hasPoDocument(WorkJob $job): bool
    {
        return (PoStatus::forJobs([$job->fresh() ?? $job])[$job->id]['po']['document_id'] ?? null) !== null;
    }

    private static function searchedSince(WorkJob $job, CarbonImmutable $since): bool
    {
        $at = ((array) ($job->gather_state ?? []))['po_search_at'] ?? null;
        if (! is_string($at) || $at === '') {
            return false;
        }
        try {
            return CarbonImmutable::parse($at)->greaterThan($since);
        } catch (Throwable) {
            return false;
        }
    }

    /** Out of its 45 seconds, or of the time, Gmail quota units or Gmail's patience left in GatherFromGmail's run. */
    private function outOfTime(): bool
    {
        return abs((float) $this->started->diffInSeconds(CarbonImmutable::now())) >= self::BUDGET_SECONDS
            || ! GoogleAuth::room(self::FETCH_UNITS, self::FETCH_SECONDS);
    }

    /**
     * Keep where the round got to: the passes finished, and when a round ends (every pass finished, or a PO linked) the
     * time it ended, starting the next round afresh.
     *
     * @param  list<string>  $finished
     */
    private function save(WorkJob $job, array $finished, array $out): array
    {
        $job->refresh();
        $state = (array) ($job->gather_state ?? []);
        if ($out['done'] || $out['linked']) {
            $out['done'] = true;
            $state['po_search_at'] = CarbonImmutable::now()->format('Y-m-d H:i');
            $state['po_passes'] = [];
        } else {
            $state['po_passes'] = array_values(array_unique($finished));
        }
        $job->forceFill(['gather_state' => $state])->save();

        return $out;
    }
}
