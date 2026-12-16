<?php

namespace App\Domain\Jobs;

use App\Domain\Charges\CostUnits;
use App\Domain\Clients\ClientIds;
use App\Domain\Income\IncomeClient;
use App\Domain\Invoices\InvoicePayments;
use App\Domain\Invoices\InvoiceService;
use App\Models\Allocation;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\WorkJob;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;

/**
 * Whether a job has been billed, worked out the same way everywhere (the to-do list's "Invoice <job>", the finished-job
 * nudge, the map, the income chips and "Still owed by"): it has an issued (or legacy paid) invoice, or confirmed
 * business income on it, with or without an invoice of another job ("one invoice for three shows", or paid without an
 * Expend invoice), as JobCloseout counts it. A job paid like that doesn't ask to be invoiced.
 *
 * Always by the paying client, never the end client.
 */
final class JobBilling
{
    /** How long before a job's first day a client's payment with no job may be for it (a deposit). */
    public const BEFORE_DAYS = 30;

    /** How long after a job's last day a client's payment with no job may be for it. */
    public const AFTER_DAYS = 120;

    /**
     * How far back "Still owed" looks: a job that finished more than this many days before the payment (or, with no
     * payment, before today) isn't offered as what's still owed. Older ones are counted on the client's page.
     */
    public const OWED_DAYS = 365;

    /**
     * The jobs that have been billed, of these.
     *
     * @param  iterable<int|WorkJob>  $jobs
     * @return array<int, true> by job id
     */
    public static function billed(iterable $jobs): array
    {
        $ids = collect($jobs)->map(fn ($j) => (int) ($j instanceof WorkJob ? $j->id : $j))->filter()->unique()->values();
        $out = [];
        if ($ids->isEmpty()) {
            return $out;
        }
        foreach ($ids->chunk(500) as $chunk) {
            $chunk = $chunk->values()->all();
            foreach (Invoice::query()->whereIn('work_job_id', $chunk)->whereIn('status', InvoicePayments::PAYABLE)->distinct()->pluck('work_job_id') as $id) {
                $out[(int) $id] = true;
            }
            // Confirmed income on the job, net of money paid back, from active statements (a held statement's lines
            // count nowhere).
            $paid = Allocation::query()->where('kind', 'business_income')->whereNotNull('confirmed_at')->whereIn('work_job_id', $chunk)
                ->where(fn ($q) => $q->whereNull('bank_transaction_id')->orWhereHas('transaction'))
                ->groupBy('work_job_id')->havingRaw('SUM(amount_pence) > 0')->pluck('work_job_id');
            foreach ($paid as $id) {
                $out[(int) $id] = true;
            }
        }

        return $out;
    }

    /**
     * Of these jobs billed by income alone (no issued invoice), those whose confirmed income is less than their work
     * comes to (the fee, or the rate for the days or hours: CostUnits::work): a deposit, or part of the fee. Each with
     * what came in and what the work comes to, in pence. A job whose work has no amount isn't listed (any income pays
     * it).
     *
     * @param  iterable<int|WorkJob>  $jobs
     * @param  array<int, true>|null  $billed  billed() for these jobs, when the caller has it already
     * @return array<int, array{paid:int, expected:int}> by job id
     */
    public static function short(iterable $jobs, ?array $billed = null): array
    {
        $jobs = collect($jobs);
        $billed ??= self::billed($jobs);
        $ids = $jobs->map(fn ($j) => (int) ($j instanceof WorkJob ? $j->id : $j))->filter(fn (int $id) => isset($billed[$id]))->unique()->values();
        if ($ids->isEmpty()) {
            return [];
        }
        $invoiced = Invoice::query()->whereIn('work_job_id', $ids->all())->whereIn('status', InvoicePayments::PAYABLE)->distinct()->pluck('work_job_id')
            ->map(fn ($id) => (int) $id)->flip();
        $ids = $ids->reject(fn (int $id) => isset($invoiced[$id]))->values();
        if ($ids->isEmpty()) {
            return [];
        }
        $paid = Allocation::query()->where('kind', 'business_income')->whereNotNull('confirmed_at')->whereIn('work_job_id', $ids->all())
            ->where(fn ($q) => $q->whereNull('bank_transaction_id')->orWhereHas('transaction'))
            ->groupBy('work_job_id')->selectRaw('work_job_id, SUM(amount_pence) AS paid')->pluck('paid', 'work_job_id');
        $loaded = $jobs->filter(fn ($j) => $j instanceof WorkJob)->keyBy('id');
        $missing = $ids->reject(fn (int $id) => $loaded->has($id))->values()->all();
        if ($missing !== []) {
            $loaded = $loaded->union(WorkJob::query()->whereIn('id', $missing)->get()->keyBy('id'));
        }
        $out = [];
        foreach ($ids as $id) {
            $job = $loaded[$id] ?? null;
            if ($job === null) {
                continue;
            }
            $expected = 0;
            foreach (CostUnits::work($job) as $w) {
                if ($w['unit_price_minor'] !== null) {
                    $expected += InvoiceService::lineAmount((string) $w['quantity'], (int) $w['unit_price_minor']);
                }
            }
            $in = (int) ($paid[$id] ?? 0);
            if ($expected > 0 && $in < $expected) {
                $out[$id] = ['paid' => $in, 'expected' => $expected];
            }
        }

        return $out;
    }

    /** Whether one job has been billed. */
    public static function isBilled(WorkJob|int $job): bool
    {
        $id = (int) ($job instanceof WorkJob ? $job->id : $job);

        return isset(self::billed([$id])[$id]);
    }

    /**
     * A client's finished jobs with nothing billed (cancelled jobs left out), the latest first: what that client may
     * still owe you for. A client merged into this one counts as this one.
     *
     * Only jobs that finished in the OWED_DAYS before the day: for a payment ($by, the day it came in), jobs that ended
     * on or before that day, so a job finished after the payment is never "still owed" for it; with no day, the year
     * before today (the client's page, the job search without a payment). The days, and what's billed, are in the
     * query, before the limit, so later jobs (billed or not) never push the right one out. olderOwed() counts the ones
     * before that.
     *
     * @return EloquentCollection<int, WorkJob>
     */
    public static function owed(int $clientId, int $limit = 20, CarbonInterface|string|null $by = null): EloquentCollection
    {
        return self::owedQuery($clientId, $by)->orderByDesc('ends_on')->orderByDesc('id')->limit(max(1, $limit))->get();
    }

    /**
     * owed()'s first $limit jobs, and how many it would list with no limit: the client's page says "and 4 more" when it
     * lists fewer than there are, so its count is the client list's. The query is built once (its clients looked up
     * once), so the page makes the same number of queries however many jobs there are.
     *
     * @return array{jobs: EloquentCollection<int, WorkJob>, count: int}
     */
    public static function owedWithCount(int $clientId, int $limit = 20): array
    {
        $query = self::owedQuery($clientId, null);

        return ['jobs' => (clone $query)->orderByDesc('ends_on')->orderByDesc('id')->limit(max(1, $limit))->get(), 'count' => $query->count()];
    }

    /** @return Builder<WorkJob> owed()'s jobs, in no order and with no limit */
    private static function owedQuery(int $clientId, CarbonInterface|string|null $by): Builder
    {
        $day = $by === null ? null : CarbonImmutable::parse($by instanceof CarbonInterface ? $by->format('Y-m-d') : $by)->startOfDay();
        $from = ($day ?? CarbonImmutable::parse(today()->format('Y-m-d')))->subDays(self::OWED_DAYS)->format('Y-m-d');

        return self::unbilled($clientId)
            ->whereDate('ends_on', '<', today()->format('Y-m-d'))->whereDate('ends_on', '>=', $from)
            ->when($day !== null, fn ($q) => $q->whereDate('ends_on', '<=', $day->format('Y-m-d')));
    }

    /**
     * For every client at once (one query), how many jobs owed() lists for them with no day: finished in the year before
     * today, not cancelled, nothing billed. A merged client's jobs count as the client they went into. The client list's
     * "to invoice" count, so it says what the client's page lists.
     *
     * @return array<int, int> by client id (clients with none left out)
     */
    public static function owedCounts(): array
    {
        $from = today()->subDays(self::OWED_DAYS)->format('Y-m-d');
        $counts = self::unbilled(null)->whereNotNull('client_id')
            ->whereDate('ends_on', '<', today()->format('Y-m-d'))->whereDate('ends_on', '>=', $from)
            ->groupBy('client_id')->selectRaw('client_id, COUNT(*) AS jobs')->pluck('jobs', 'client_id');
        $into = ClientIds::resolveMany($counts->keys());
        $out = [];
        foreach ($counts as $client => $n) {
            $id = $into[(int) $client] ?? (int) $client;
            $out[$id] = ($out[$id] ?? 0) + (int) $n;
        }

        return $out;
    }

    /**
     * How many of a client's finished jobs with nothing billed (cancelled jobs left out) ended before the year owed()
     * looks at, and that first day of the year: "3 older jobs, finished before 16 Dec 2025, have nothing billed or
     * paid" on the client's page. One count. A job with a draft invoice isn't counted: the page lists its draft
     * ("Check the draft") already.
     *
     * @return array{count:int, before:string}
     */
    public static function olderOwed(int $clientId): array
    {
        $before = today()->subDays(self::OWED_DAYS)->format('Y-m-d');

        return ['count' => self::unbilled($clientId)->whereDate('ends_on', '<', $before)
            ->whereDoesntHave('invoices', fn ($q) => $q->where('status', 'draft'))->count(), 'before' => $before];
    }

    /**
     * A client's jobs (a merged client's as theirs; every client's for null) not cancelled and with nothing billed, as
     * billed() works it out, in the query: no issued (or legacy paid) invoice, and no confirmed business income on the
     * job, net of money paid back, from active statements.
     *
     * @return Builder<WorkJob>
     */
    private static function unbilled(?int $clientId): Builder
    {
        // The jobs billed by income: a NOT IN list never holds a null (a null would hide every job).
        $paid = Allocation::query()->select('work_job_id')->where('kind', 'business_income')->whereNotNull('confirmed_at')->whereNotNull('work_job_id')
            ->where(fn ($q) => $q->whereNull('bank_transaction_id')->orWhereHas('transaction'))
            ->groupBy('work_job_id')->havingRaw('SUM(amount_pence) > 0');

        return WorkJob::query()->when($clientId !== null, fn ($q) => $q->whereIn('client_id', self::clientIds($clientId)))->where('status', '!=', 'cancelled')
            ->whereDoesntHave('invoices', fn ($q) => $q->whereIn('status', InvoicePayments::PAYABLE))
            ->whereNotIn('id', $paid);
    }

    /**
     * Confirmed payments the job's client made with no job and no invoice, posted from 30 days before its first day to
     * 120 days after its last: "Acme Events paid £450 on 3 Mar with no job: was it for this?". Only money in, on
     * active statements, oldest first, each line with its payment.
     *
     * @return EloquentCollection<int, Allocation>
     */
    public static function clientOnlyAfter(WorkJob $job): EloquentCollection
    {
        if ($job->client_id === null || $job->starts_on === null || $job->ends_on === null) {
            return new EloquentCollection;
        }
        $from = $job->starts_on->copy()->subDays(self::BEFORE_DAYS)->format('Y-m-d');
        $to = $job->ends_on->copy()->addDays(self::AFTER_DAYS)->format('Y-m-d');

        return Allocation::query()->select('allocations.*')
            ->join('bank_transactions as jb_tx', 'jb_tx.id', '=', 'allocations.bank_transaction_id')
            ->where('jb_tx.state', 'active')->whereDate('jb_tx.posted_on', '>=', $from)->whereDate('jb_tx.posted_on', '<=', $to)
            ->where('allocations.kind', 'business_income')->whereNotNull('allocations.confirmed_at')->where('allocations.amount_pence', '>', 0)
            ->whereNull('allocations.work_job_id')->whereNull('allocations.invoice_id')
            ->whereIn('allocations.client_id', self::clientIds((int) $job->client_id))
            ->orderBy('jb_tx.posted_on')->orderBy('allocations.id')
            ->with('transaction')->get();
    }

    /**
     * A client and every client merged into it (or, for a merged client, the one it went into and its other
     * duplicates): the rows that count as one client.
     *
     * @return list<int>
     */
    private static function clientIds(int $clientId): array
    {
        $into = IncomeClient::resolve($clientId) ?? $clientId;

        return Client::query()->whereKey($into)->orWhere('merged_into_id', $into)->pluck('id')->map(fn ($id) => (int) $id)->unique()->values()->all();
    }
}
