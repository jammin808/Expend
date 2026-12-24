<?php

namespace App\Domain\Jobs;

use App\Domain\Audit\AuditLog;
use App\Domain\Charges\CostWords;
use App\Domain\Income\Lines;
use App\Domain\Intel\Provenance;
use App\Domain\Intel\Vetoes;
use App\Domain\Ledger\AllocationWriter;
use App\Domain\Matching\Categoriser;
use App\Domain\Matching\Suggester;
use App\Domain\Travel\TravelDays;
use App\Domain\Travel\TravelMatcher;
use App\Models\Allocation;
use App\Models\BankTransaction;
use App\Models\Category;
use App\Models\Document;
use App\Models\JobLinkRestore;
use App\Models\ManualExpense;
use App\Models\MerchantRule;
use App\Models\MileageTrip;
use App\Models\QuickEntry;
use App\Models\Setting;
use App\Models\TaxYear;
use App\Models\TravelItem;
use App\Models\WorkJob;
use App\Support\Money;
use App\Support\UkTaxYear;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/**
 * Your rule (Dec 2026): "When a cost is linked to a job it should be classed as a business expense." The one place it's
 * applied, called by every link you make (or suggested link you accept) and every unlink:
 *
 *  - a bank line or hand-added expense (linkCost): undecided, a suggestion, or personal becomes a business expense at
 *    100% on the job, as your decision ("Linked to Leeds Arena: a cost on a job is a business expense"). Part business
 *    (a business line under 100%, or business and personal parts) keeps its parts and only the business part goes on
 *    the job. Money in, transfers, tax, drawings and loans are never turned into a cost. Its category is the one its
 *    lines already say, else its stay's or journey's kind, else what you usually decide for the merchant
 *    (Categoriser); with none, you're asked to pick one (never guessed);
 *  - a stay or journey (linkedTravel): undecided or personal becomes Business on the job, and so does its payment
 *    (TravelMatcher::decide). Part business, booked by the client, and recharged stay as you chose;
 *  - a mileage trip (linkedTrip): undecided or personal becomes Business (MileageTrip decision). A trip you mark
 *    personal while it's on a job stays personal, and is listed for you;
 *  - a receipt (linkedDocument): the cost it's firmly tied to (the expense or bank line its phone entry was added as).
 *    A payment only matched to a receipt on the fly is a suggestion, and is left alone.
 *
 * What it was before is remembered (job_link_restores), so taking it off the job puts it back as it was, but only
 * while it still says what the rule wrote: anything you changed since stands. A suggestion Expend makes on its own
 * (an unconfirmed line, a stay linked by the matcher) changes nothing until you accept it. A locked tax year never
 * changes: a stay linked in one is linked but left as it was, and listed for you (CHECK, shown on the to-do list).
 */
final class JobCostRule
{
    /** Settings: what was linked to a job but left as it was, for you to look at (the to-do list's "Costs on a job to check"). */
    public const CHECK = 'job_costs_to_check';

    /** Why each was left, in words. */
    public const WHY = [
        'locked' => 'its tax year is locked',
        'personal' => 'you marked it personal',
        'set_aside' => 'you said it’s not a business cost',
        'other_kind' => 'it’s recorded as something other than a cost',
        'needs_category' => 'it needs a category first',
        'paid_personal' => 'you decided its payment as personal',
        'nights' => 'only some of its nights are around the job’s days',
    ];

    /** What unlinkCost() did. */
    public const RESTORED = 'restored';

    public const UNLINK_CHANGED = 'changed';

    public const UNLINK_LOCKED = 'locked';

    public const NOT_LINKED = 'none';

    public function __construct(private AllocationWriter $writer, private TravelMatcher $matcher) {}

    /** The reason a cost made business by linking it says, in its history. */
    public static function reason(WorkJob $job): string
    {
        return 'Linked to '.$job->title.': a cost on a job is a business expense (your rule)';
    }

    // ---------------------------------------------------------------- bank lines and hand-added expenses

    /**
     * What linking this payment or expense to the job does to its lines, without writing anything.
     *
     * The status is change (with its lines; classify when it wasn't a business cost you'd decided before), already,
     * money_in (nothing on it is a cost), other_kind (a transfer, tax, drawings, a loan…), on_other (a cost on another
     * job) or needs_category.
     *
     * @param  Collection<int, Allocation>  $allocations  its lines now
     * @return array{status:string, lines?:list<array<string, mixed>>, classify?:bool, kind?:string, job_id?:int}
     */
    public function plan(BankTransaction|ManualExpense $source, Collection $allocations, WorkJob $job, ?int $categoryHint = null): array
    {
        $amount = (int) $source->amount_pence;
        $jobId = (int) $job->id;
        $lines = Lines::from($allocations);
        $onJob = function (array $lines) use ($jobId): array {
            foreach ($lines as $i => $l) {
                if ($l['kind'] === 'business_expense' && $l['work_job_id'] === null) {
                    $lines[$i]['work_job_id'] = $jobId;
                }
            }

            return $lines;
        };
        $other = $allocations->first(fn (Allocation $a) => $a->work_job_id !== null && (int) $a->work_job_id !== $jobId && $a->kind === 'business_expense');
        if ($other) {
            return ['status' => 'on_other', 'job_id' => (int) $other->work_job_id];
        }
        if ($amount > 0) {
            // Money in is never made a cost: only a refund (business costs coming back) goes on the job as it is.
            if (! $allocations->contains('kind', 'business_expense')) {
                return ['status' => 'money_in'];
            }
            $want = $onJob($lines);
            $open = $allocations->every(fn (Allocation $a) => ! $a->is_manual && $a->confirmed_at === null);

            // An Expend suggestion accepted this way is remembered, so taking it off puts the suggestion back.
            return $want === $lines && ! $open ? ['status' => 'already'] : ['status' => 'change', 'lines' => $want, 'classify' => $open];
        }
        if ($odd = $allocations->first(fn (Allocation $a) => ! in_array($a->kind, ['business_expense', 'personal'], true))) {
            return ['status' => 'other_kind', 'kind' => (string) $odd->kind];
        }
        $open = $allocations->isEmpty() || $allocations->every(fn (Allocation $a) => ! $a->is_manual && $a->confirmed_at === null);
        $business = $allocations->where('kind', 'business_expense');
        $partial = $allocations->contains('kind', 'personal') || $business->contains(fn (Allocation $a) => $a->business_use_pct !== null && (int) $a->business_use_pct < 100);
        if ($business->isNotEmpty() && $open && $partial) {
            // Part business only as Expend suggested it: the share was never yours, so your rule makes all of it business.
            $category = $categoryHint ?? ($business->first()->category_id !== null ? (int) $business->first()->category_id : $this->categoryFor($source));
            if ($category === null) {
                return ['status' => 'needs_category'];
            }

            return ['status' => 'change', 'lines' => AllocationWriter::lines($amount, 'business_expense', $category, $jobId, 100, $business->first()->note), 'classify' => true];
        }
        if ($business->isNotEmpty()) {
            // A business cost already (or a suggestion of one, its parts as suggested): only the job goes on it.
            $want = $onJob($lines);

            return $want === $lines && ! $open ? ['status' => 'already'] : ['status' => 'change', 'lines' => $want, 'classify' => $open];
        }
        // Undecided, guessed personal, or personal: the whole of it is a business cost on the job.
        $category = $categoryHint ?? $this->categoryFor($source);
        if ($category === null) {
            return ['status' => 'needs_category'];
        }
        $note = $allocations->first()?->note;

        return ['status' => 'change', 'lines' => AllocationWriter::lines($amount, 'business_expense', $category, $jobId, 100, $note), 'classify' => true];
    }

    /**
     * You linked this payment or expense to the job (the job's "Link", accepting a cost the job's search found, a
     * receipt you put on it): it's a business expense on the job now, as your decision. What it was is remembered for
     * when it's taken off. Refused, with what to do, for a locked year, money in that isn't a refund, a transfer or
     * loan, one on another job, and one that needs a category.
     *
     * @return string what happened, for the message you see
     *
     * @throws InvalidArgumentException
     */
    public function linkCost(BankTransaction|ManualExpense $source, WorkJob $job, ?string $reason = null, ?int $categoryHint = null): string
    {
        $this->assertOpen($source);
        $was = $source->allocations()->get();
        $plan = $this->plan($source, $was, $job, $categoryHint);
        $what = $source instanceof BankTransaction ? 'payment' : 'expense';
        switch ($plan['status']) {
            case 'already':
                return 'It’s on the job already, as a business expense.';
            case 'on_other':
                throw new InvalidArgumentException('That '.$what.' is on '.(WorkJob::query()->whereKey($plan['job_id'])->value('title') ?? 'another job').', so it’s left there. Open it to move it.');
            case 'money_in':
                throw new InvalidArgumentException('That’s money in, not a cost. Open it to say what it is.');
            case 'other_kind':
                throw new InvalidArgumentException('That '.$what.' is recorded as '.mb_strtolower(Allocation::KINDS[$plan['kind']] ?? $plan['kind']).', not a cost, so it’s left as it is. Open it to change that first.');
            case 'needs_category':
                throw new InvalidArgumentException('Pick a category for it first: open the '.$what.', choose Business expense and a category, and put it on the job there.');
        }
        $before = self::snapshot($was);
        $this->writer->decide($source, $plan['lines'], 'you', true, $reason ?? self::reason($job));
        if (Vetoes::isOpenSuggestion($was) && self::withoutJobs(Lines::from($was)) !== self::withoutJobs($plan['lines'])) {
            // Decided otherwise than Expend suggested (not only put on the job): remembered, as any such answer is.
            Vetoes::fromSuggestion($source, $was, $plan['lines'], 'changed');
        }
        // Remembered whenever the link changed its lines (made it business, or only put it on the job), so taking it
        // off puts it back as it was.
        self::remember(self::ref($source), (int) $job->id, $before, Lines::from($source->allocations()->get()), 'you');
        self::settle(self::ref($source));

        return $plan['classify'] ? 'Added to the job’s costs, as a business expense.' : 'Added to the job’s costs.';
    }

    /**
     * Taken off the job: when the link changed it, and it still says what that wrote, it goes back to how it was
     * (undecided, the suggestion it had, personal, a business cost with no job) as your decision: RESTORED. Anything
     * you changed since stands (UNLINK_CHANGED: the caller takes the job off as before); in a locked year nothing
     * changes (UNLINK_LOCKED, and what it was stays remembered). NOT_LINKED: the link didn't change it.
     */
    public function unlinkCost(BankTransaction|ManualExpense $source, WorkJob|int $job): string
    {
        $jobId = $job instanceof WorkJob ? (int) $job->id : $job;
        $row = JobLinkRestore::query()->where('subject_ref', self::ref($source))->where('work_job_id', $jobId)->first();
        if (! $row) {
            return self::NOT_LINKED;
        }
        if ($this->locked($this->writer->taxYearOf($source))) {
            return self::UNLINK_LOCKED; // nothing changes, and what it was stays remembered for when the year is open
        }
        $row->delete();
        if (Lines::from($source->allocations()->get()) !== $row->after) {
            return self::UNLINK_CHANGED;
        }
        // What saying yes to it recorded (a veto on Expend's suggestion) goes too: it's as it was before.
        Vetoes::liftSinceLastDecision($source, self::unlinkReason($job));
        $this->restoreLines($source, $row->before ?? [], self::unlinkReason($job));

        return self::RESTORED;
    }

    /**
     * The backfill's version of linkCost() for a cost already linked before your rule (JobBusinessSweep): written as
     * an automatic decision you allowed (policy, confirmed, method jobs.business; actor system for what it replaces),
     * remembered like a link of yours. The sweep only calls it for a cost that's undecided, an Expend suggestion, or
     * personal from before the link. Nothing is written unless all of it is.
     */
    public function linkCostBySystem(BankTransaction|ManualExpense $source, WorkJob $job): bool
    {
        $this->assertOpen($source);
        $was = $source->allocations()->get();
        $plan = $this->plan($source, $was, $job);
        if ($plan['status'] !== 'change') {
            return false;
        }
        $reason = self::reason($job);
        $before = self::snapshot($was);

        return DB::transaction(function () use ($source, $was, $plan, $reason, $before, $job) {
            if ($was->contains(fn (Allocation $a) => $a->is_manual || $a->confirmed_at !== null)) {
                $this->writer->clear($source, $reason, 'system');
            }
            if (! $this->writer->decide($source, $plan['lines'], 'policy', true, $reason, null,
                new Provenance('jobs.business', [self::ref($source), 'job:'.$job->id]), true)) {
                throw new InvalidArgumentException('Its lines couldn’t be written ('.($this->writer->refused ?? 'refused').').');
            }
            self::remember(self::ref($source), (int) $job->id, $before, Lines::from($source->allocations()->get()), 'system');
            self::settle(self::ref($source));

            return true;
        });
    }

    // ---------------------------------------------------------------- stays and journeys

    /**
     * A stay or journey linked to the job by you (or, $by 'system', by the backfill on your rule): undecided or
     * personal, it's decided Business on the job, and so is its payment. Part business, client-booked and recharged
     * stay as you chose. A locked year leaves it as it was and lists it for you.
     *
     * @return string|null what to tell you, when there's something to say
     */
    public function linkedTravel(TravelItem $item, WorkJob $job, string $by = 'you'): ?string
    {
        $item->refresh();
        if (! in_array($item->decision, [null, 'personal'], true) || $item->status === 'cancelled') {
            return null;
        }
        $payment = $item->transaction;
        $year = $payment ? (string) $payment->tax_year : UkTaxYear::fromDate($item->starts_on)->label();
        if ($this->locked($year)) {
            self::flag('travel:'.$item->id, (int) $job->id, 'locked', self::travelWords($item), $year);

            return "{$year} is locked, so it stays ".($item->decision === 'personal' ? 'personal' : 'undecided').'. Unlock the year to make it a business expense.';
        }
        if ($this->someNightsOff($item)) {
            // An extra night before or after the work may be personal: how many nights were for work is yours to say.
            self::flag('travel:'.$item->id, (int) $job->id, 'nights', self::travelWords($item));

            return 'Some of its nights aren’t around the job’s days, so it’s left for you: decide it on Stays and travel.';
        }
        $before = ['decision' => $item->decision, 'business_nights' => $item->business_nights, 'note' => $item->note,
            'decided_at' => $item->decided_at?->format('Y-m-d H:i:s'),
            'payment' => $payment ? ['tx' => (int) $payment->id, 'lines' => self::snapshot($payment->allocations()->get())] : null];
        $note = null;
        $reason = $by === 'you' ? null : self::reason($job);
        // A decision on the payment itself (yours, or a rule's you allowed): it goes through the rule as any cost does,
        // so a part-business share stays and only the job goes on it.
        $lines = $payment?->allocations()->get();
        $own = $by === 'you' && $payment && $lines->contains(fn (Allocation $a) => $a->is_manual || $a->confirmed_at !== null)
            && ! TravelMatcher::stayWrote($item, $lines) && ! self::wroteForLink($item, $payment, $lines);
        $outcome = $this->matcher->decide($item, 'business', (int) $job->id, null, $item->note, $by, $reason, $own);
        if ($outcome === 'kept' && $by === 'you' && $payment) {
            // Its payment you'd decided yourself: the rule applies to it too (a split of your own keeps its parts).
            try {
                $this->linkCost($payment->fresh(), $job, null, self::travelCategory($item));
            } catch (InvalidArgumentException $e) {
                $note = 'Its payment was left as you had it: '.lcfirst($e->getMessage());
            }
        }
        $item->refresh();
        $after = ['decision' => $item->decision, 'decided_at' => $item->decided_at?->format('Y-m-d H:i:s'),
            'payment' => $payment ? ['tx' => (int) $payment->id, 'lines' => Lines::from($payment->allocations()->get())] : null];
        self::remember('travel:'.$item->id, (int) $job->id, $before, $after, $by);
        self::settle('travel:'.$item->id);

        return $note ?? 'It’s a business expense now.';
    }

    /**
     * Whether an undecided hotel stay has nights that aren't around any job's days (TravelDays::stayNights: an extra
     * night before or after the work). Its split is yours to decide, so linking it decides nothing. Read only. A stay
     * you'd decided personal is your own answer, changed by your link to all business.
     */
    public function someNightsOff(TravelItem $item): bool
    {
        if ($item->kind !== 'hotel' || $item->decision !== null) {
            return false;
        }
        $verdicts = app(TravelDays::class)->stayNights($item->nights());

        return $verdicts !== [] && count(array_filter($verdicts, fn (array $v) => in_array($v['verdict'], ['business', 'review'], true))) < count($verdicts);
    }

    /**
     * A stay or journey you took off the job: when linking it made it business, and it's still the decision that wrote
     * (and its payment still says what it wrote), both go back to how they were. Anything you changed since stands.
     */
    public function unlinkedTravel(TravelItem $item, int $jobId): ?string
    {
        $row = JobLinkRestore::query()->where('subject_ref', 'travel:'.$item->id)->where('work_job_id', $jobId)->first();
        if (! $row) {
            return null;
        }
        $item->refresh();
        $after = $row->after;
        if ($item->decision !== 'business' || $item->decided_at?->format('Y-m-d H:i:s') !== ($after['decided_at'] ?? null)) {
            $row->delete();

            return null; // decided again since: yours stands
        }
        $before = $row->before ?? [];
        $payment = isset($before['payment']['tx']) ? BankTransaction::query()->find((int) $before['payment']['tx']) : null;
        $year = $payment ? (string) $payment->tax_year : UkTaxYear::fromDate($item->starts_on)->label();
        if ($this->locked($year)) {
            // Nothing changes in a locked year; what it was stays remembered for when the year is open again.
            return "{$year} is locked, so it stays a business expense.";
        }
        $row->delete();
        $reason = self::unlinkReason($jobId);
        DB::transaction(function () use ($item, $before, $payment, $after, $reason, $jobId) {
            AuditLog::lockHead();
            $item = TravelItem::query()->whereKey($item->id)->lockForUpdate()->firstOrFail();
            $was = $item->only(['decision', 'business_nights', 'note']);
            $item->forceFill([
                'decision' => $before['decision'] ?? null, 'business_nights' => $before['business_nights'] ?? null, 'note' => $before['note'] ?? null,
                'decided_at' => isset($before['decided_at']) ? CarbonImmutable::parse($before['decided_at']) : null,
            ])->save();
            AuditLog::record('travel.decided', $item, $was, $item->only(['decision', 'business_nights', 'note']) + ['payment' => $payment ? 'restored' : 'none'], $reason);
            if ($payment && (int) $item->bank_transaction_id === (int) $payment->id
                && Lines::from($payment->allocations()->get()) === ($after['payment']['lines'] ?? null)) {
                $this->restoreLines($payment, $before['payment']['lines'] ?? [], $reason);
            }
            if ($payment) {
                JobLinkRestore::query()->where('subject_ref', 'tx:'.$payment->id)->where('work_job_id', $jobId)->delete();
            }
        });

        return null;
    }

    // ---------------------------------------------------------------- mileage trips

    /**
     * A mileage trip put on the job by you (on the Mileage page; a trip you accept from Expend's list is added on its
     * job already, as business): undecided or personal, it's decided Business, as your decision. What it was is
     * remembered (job_link_restores, trip:7), so taking it off the job puts it back. A locked year leaves it as it was
     * and lists it for you. Call it inside a transaction that holds the audit head.
     *
     * @return string|null what to tell you, when there's something to say
     */
    public function linkedTrip(MileageTrip $trip, WorkJob $job, string $by = 'you'): ?string
    {
        $trip->refresh();
        if ($trip->decision === 'business') {
            self::settle('trip:'.$trip->id);

            return null;
        }
        if ($this->locked((string) $trip->tax_year)) {
            self::flag('trip:'.$trip->id, (int) $job->id, 'locked', self::tripWords($trip), (string) $trip->tax_year);

            return "{$trip->tax_year} is locked, so the trip stays ".($trip->decision === 'personal' ? 'personal' : 'as it was').'.';
        }
        $was = $trip->decision;
        $before = self::tripState($trip);
        $trip->forceFill(['decision' => 'business', 'decided_by' => 'you', 'decided_at' => now()])->save();
        AuditLog::record('mileage.decided', $trip, ['decision' => $was, 'decided_by' => $before['decided_by']], ['decision' => 'business', 'decided_by' => 'you'],
            $by === 'you' ? null : self::reason($job), $by);
        self::remember('trip:'.$trip->id, (int) $job->id, $before, ['decision' => 'business', 'decided_at' => $trip->decided_at?->format('Y-m-d H:i:s')], $by);
        self::settle('trip:'.$trip->id);

        return $was === 'personal' ? 'It’s a business trip now.' : null;
    }

    /**
     * A mileage trip you took off the job: when linking it made it business, and that's still its decision, it goes back
     * to how it was (personal, or undecided). Anything you changed since stands. A locked year changes nothing, and what
     * it was stays remembered.
     */
    public function unlinkedTrip(MileageTrip $trip, int $jobId): ?string
    {
        self::settle('trip:'.$trip->id);
        $row = JobLinkRestore::query()->where('subject_ref', 'trip:'.$trip->id)->where('work_job_id', $jobId)->first();
        if (! $row) {
            return null;
        }
        $trip->refresh();
        if ($trip->decision !== 'business' || $trip->decided_at?->format('Y-m-d H:i:s') !== ($row->after['decided_at'] ?? null)) {
            $row->delete();

            return null; // decided again since: yours stands
        }
        if ($this->locked((string) $trip->tax_year)) {
            return "{$trip->tax_year} is locked, so the trip stays business.";
        }
        $row->delete();
        $before = $row->before ?? [];
        $trip->forceFill([
            'decision' => $before['decision'] ?? null, 'decided_by' => $before['decided_by'] ?? null,
            'decided_at' => isset($before['decided_at']) ? CarbonImmutable::parse($before['decided_at']) : null,
        ])->save();
        AuditLog::record('mileage.decided', $trip, ['decision' => 'business', 'decided_by' => 'you'],
            ['decision' => $trip->decision, 'decided_by' => $trip->decided_by], self::unlinkReason($jobId));

        return $trip->decision === 'personal' ? 'It’s back to personal, as it was before you put it on the job.' : null;
    }

    /**
     * A mileage trip moved from one job to another by you: what it was before the first link still applies. A business
     * trip stays business. One you marked personal stays personal (moving it says which job, not whether it was for
     * work): your choice stands, and it's listed against the new job for you to check. One with no decision is put on
     * the new job by you, so your rule makes it business.
     */
    public function movedTrip(MileageTrip $trip, int $from, WorkJob $to): ?string
    {
        if ($from !== (int) $to->id) {
            self::settle('trip:'.$trip->id);
            self::moved('trip:'.$trip->id, $from, (int) $to->id);
        }
        $trip->refresh();
        if ($trip->decision === 'personal') {
            self::flag('trip:'.$trip->id, (int) $to->id, 'personal', self::tripWords($trip), (string) $trip->tax_year);

            return "It’s still personal, as you marked it. It’s on {$to->title} now, so it’s on your to-do list to check.";
        }

        return $this->linkedTrip($trip, $to);
    }

    /** A trip you edited but left on its job: what's listed for it says its new date, miles and year. */
    public static function relistTrip(MileageTrip $trip): void
    {
        foreach (self::listed() as $e) {
            if ($e['ref'] === 'trip:'.$trip->id) {
                self::flag($e['ref'], (int) $e['job_id'], (string) $e['why'], self::tripWords($trip), (string) $trip->tax_year);
            }
        }
    }

    /** A mileage trip in a few words, for the list: "Mileage: Home → Leeds Arena on 4 Mar 2026, 84 miles". */
    public static function tripWords(MileageTrip $trip): string
    {
        return 'Mileage: '.$trip->from_place.' → '.$trip->to_place.' on '.$trip->trip_on->format('j M Y').', '.CostWords::miles((string) $trip->miles).' miles';
    }

    /** @return array{decision:?string, decided_by:?string, decided_at:?string} */
    private static function tripState(MileageTrip $trip): array
    {
        return ['decision' => $trip->decision, 'decided_by' => $trip->decided_by, 'decided_at' => $trip->decided_at?->format('Y-m-d H:i:s')];
    }

    // ---------------------------------------------------------------- receipts

    /**
     * A receipt linked to the job by you: the cost it's firmly tied to (what its phone entry was added as: a hand-added
     * expense, or the bank line it was attached to) goes on the job as a business expense. Anything else about it
     * (a payment matched on the fly) is a suggestion, and is left alone. Never refused: what couldn't be done is said.
     */
    public function linkedDocument(Document $document, WorkJob $job): ?string
    {
        $said = [];
        foreach (self::costsOf($document) as $source) {
            $ref = self::ref($source);
            $year = $this->writer->taxYearOf($source);
            if ($this->locked($year)) {
                // Never changed in a locked year: listed for you instead (CHECK), while the receipt stays on the job.
                if (! $this->onJobAsBusiness($source, (int) $job->id)) {
                    self::flag($ref, (int) $job->id, 'locked', self::costWords($source), $year, (int) $document->id);
                }
                $said[] = "Its cost was left as it was: tax year {$year} is locked. It’s on your to-do list to look at.";

                continue;
            }
            try {
                $this->linkCost($source, $job);
            } catch (InvalidArgumentException $e) {
                $why = match ($this->plan($source, $source->allocations()->get(), $job)['status']) {
                    'money_in', 'other_kind' => 'other_kind',
                    'needs_category' => 'needs_category',
                    default => null,
                };
                if ($why !== null) {
                    self::flag($ref, (int) $job->id, $why, self::costWords($source), null, (int) $document->id);
                }
                $said[] = 'Its cost was left as it was: '.lcfirst($e->getMessage());
            }
        }

        return $said === [] ? null : implode(' ', array_unique($said));
    }

    /**
     * A receipt taken off the job: its cost goes back as it was when linking the receipt changed it. Changed since (an
     * amount you corrected, say), it still comes off the job with the receipt, keeping the rest as you set it. A cost
     * that was on the job before the receipt stays there.
     */
    public function unlinkedDocument(Document $document, int $jobId): ?string
    {
        $said = [];
        foreach (self::costsOf($document) as $source) {
            $done = $this->unlinkCost($source, $jobId);
            if ($done === self::UNLINK_CHANGED) {
                $this->takeOffJob($source, $jobId, 'Taken off '.(WorkJob::query()->whereKey($jobId)->value('title') ?? 'the job').' with its receipt');
            } elseif ($done === self::UNLINK_LOCKED) {
                $said[] = 'Its cost stays on the job: tax year '.$this->writer->taxYearOf($source).' is locked.';
            }
        }

        return $said === [] ? null : implode(' ', array_unique($said));
    }

    /**
     * A stay or journey moved from one job to another by you: its payment's lines on the first job (what you decided,
     * or what linking it wrote) move with it, so the cost is on the job the stay is on. An Expend suggestion on it is
     * left to be suggested again; a locked year keeps it where it is and lists it for you.
     */
    public function movedTravel(TravelItem $item, int $from, WorkJob $to): ?string
    {
        $toId = (int) $to->id;
        if ($from === $toId) {
            return null;
        }
        self::moved('travel:'.$item->id, $from, $toId);
        $payment = BankTransaction::query()->find($item->bank_transaction_id);
        if (! $payment) {
            return null;
        }
        $lines = $payment->allocations()->get();
        if (! $lines->contains(fn (Allocation $a) => $a->kind === 'business_expense' && (int) $a->work_job_id === $from)
            || ! $lines->contains(fn (Allocation $a) => $a->is_manual || $a->confirmed_at !== null)) {
            self::moved('tx:'.$payment->id, $from, $toId);

            return null;
        }
        $title = WorkJob::query()->whereKey($from)->value('title') ?? 'the other job';
        if ($this->locked((string) $payment->tax_year)) {
            self::flag('tx:'.$payment->id, $toId, 'locked', self::costWords($payment), (string) $payment->tax_year);

            return "Its payment stays on {$title}: tax year {$payment->tax_year} is locked. It’s on your to-do list to look at.";
        }
        $want = array_map(fn (array $l) => $l['kind'] === 'business_expense' && $l['work_job_id'] === $from ? ['work_job_id' => $toId] + $l : $l, Lines::from($lines));
        $this->writer->decide($payment, $want, 'you', true, 'Moved with '.self::travelWords($item).' from '.$title.' to '.$to->title);
        $now = Lines::from($payment->allocations()->get());
        // What it was before the first link still applies: taking it off this job puts it back as it was.
        self::moved('tx:'.$payment->id, $from, $toId);
        JobLinkRestore::query()->where('subject_ref', 'tx:'.$payment->id)->where('work_job_id', $toId)->update(['after' => json_encode($now)]);
        $row = JobLinkRestore::query()->where('subject_ref', 'travel:'.$item->id)->where('work_job_id', $toId)->first();
        if ($row && isset($row->after['payment'])) {
            $after = $row->after;
            $after['payment']['lines'] = $now;
            $row->update(['after' => $after]);
        }
        self::settle('tx:'.$payment->id);

        return 'Its payment moved with it.';
    }

    /**
     * Moved from one job to another: what it was before the first link still applies (the second link changed nothing
     * the first didn't), so taking it off the new job puts it back as it was before either.
     */
    public static function moved(string $ref, int $from, int $to): void
    {
        if ($from === $to || JobLinkRestore::query()->where('subject_ref', $ref)->where('work_job_id', $to)->exists()) {
            return;
        }
        JobLinkRestore::query()->where('subject_ref', $ref)->where('work_job_id', $from)->update(['work_job_id' => $to]);
    }

    // ---------------------------------------------------------------- what's listed for you

    /**
     * Listed for you to look at: on a job but left as it was (a locked year, personal by your choice, …). One entry per
     * cost and job; listing it again changes nothing.
     */
    public static function flag(string $ref, int $jobId, string $why, string $what, ?string $year = null, ?int $doc = null): void
    {
        $list = self::listed();
        $key = $ref.'|'.$jobId;
        $entry = ['ref' => $ref, 'job_id' => $jobId, 'why' => $why, 'what' => mb_substr($what, 0, 120), 'year' => $year] + ($doc !== null ? ['doc' => $doc] : []);
        if (($list[$key] ?? null) === $entry) {
            return;
        }
        $list[$key] = $entry;
        Setting::put(self::CHECK, $list);
    }

    /** Taken off the list: it's a business expense on its job now. */
    public static function settle(string $ref): void
    {
        $list = self::listed();
        $kept = array_filter($list, fn (array $e) => $e['ref'] !== $ref);
        if (count($kept) !== count($list)) {
            Setting::put(self::CHECK, $kept);
        }
    }

    /** @return array<string, array{ref:string, job_id:int, why:string, what:string, year:?string}> */
    public static function listed(): array
    {
        $list = Setting::get(self::CHECK);

        return is_array($list) ? array_filter($list, fn ($e) => is_array($e) && isset($e['ref'], $e['job_id'], $e['why'])) : [];
    }

    /**
     * What's on the list and still as it was: a cost on its job that still isn't a business expense there (for one
     * listed with its receipt, while the receipt is still on that job). At most four queries, and none with nothing
     * listed (the to-do list reads this on every build); five with mileage trips listed too.
     *
     * @return list<array{ref:string, job_id:int, why:string, what:string, year:?string, year_locked?:bool}>
     */
    public static function open(): array
    {
        $list = self::listed();
        if ($list === []) {
            return [];
        }
        $ids = ['tx' => [], 'exp' => [], 'travel' => [], 'quick' => [], 'trip' => []];
        $docs = [];
        foreach ($list as $e) {
            [$type, $id] = explode(':', (string) $e['ref'], 2) + [null, null];
            if (isset($ids[$type]) && ctype_digit((string) $id)) {
                $ids[$type][] = (int) $id;
            }
            if (isset($e['doc'])) {
                $docs[] = (int) $e['doc'];
            }
        }
        $lines = collect();
        if ($ids['tx'] || $ids['exp']) {
            $lines = Allocation::query()
                ->where(fn ($q) => $q->whereIn('bank_transaction_id', $ids['tx'] ?: [0])->orWhereIn('manual_expense_id', $ids['exp'] ?: [0]))
                ->get(['bank_transaction_id', 'manual_expense_id', 'work_job_id', 'kind'])
                ->groupBy(fn (Allocation $a) => $a->bank_transaction_id ? 'tx:'.$a->bank_transaction_id : 'exp:'.$a->manual_expense_id);
        }
        $docJobs = $docs ? Document::query()->whereIn('id', array_unique($docs))->pluck('work_job_id', 'id') : collect();
        $still = [];
        if ($ids['travel']) {
            foreach (TravelItem::query()->whereIn('id', $ids['travel'])->whereNotNull('work_job_id')->get(['id', 'work_job_id', 'decision']) as $t) {
                if (! in_array($t->decision, ['business', 'mixed', 'client_booked', 'recharge'], true)) {
                    $still['travel:'.$t->id.'|'.$t->work_job_id] = true;
                }
            }
        }
        $tripLocked = [];
        if ($ids['trip']) {
            // A trip still on the job that isn't business there (you marked it personal, or a locked year left it as it
            // was), with whether its year is locked now (the to-do list's words say so).
            $trips = MileageTrip::query()->leftJoin('tax_years', 'tax_years.label', '=', 'mileage_trips.tax_year')
                ->whereIn('mileage_trips.id', $ids['trip'])->whereNotNull('mileage_trips.work_job_id')
                ->where(fn ($q) => $q->whereNull('mileage_trips.decision')->orWhere('mileage_trips.decision', '!=', 'business'))
                ->get(['mileage_trips.id', 'mileage_trips.work_job_id', 'mileage_trips.decision', 'tax_years.locked_at']);
            foreach ($trips as $t) {
                $tripLocked['trip:'.$t->id] = $t->getAttribute('locked_at') !== null;
                $still['trip:'.$t->id.'|'.$t->work_job_id] = $t->decision === 'personal' ? 'personal' : 'locked';
            }
        }
        if ($ids['quick']) {
            foreach (QuickEntry::query()->whereIn('id', $ids['quick'])->where('status', 'set_aside')->whereNotNull('work_job_id')->get(['id', 'work_job_id']) as $q) {
                $still['quick:'.$q->id.'|'.$q->work_job_id] = true;
            }
        }

        $list = array_map(fn (array $e) => isset($tripLocked[$e['ref']]) ? $e + ['year_locked' => $tripLocked[$e['ref']]] : $e, $list);

        return array_values(array_filter($list, function (array $e, string $key) use ($still, $lines, $docJobs) {
            if (str_starts_with((string) $e['ref'], 'trip:')) {
                // Personal by your choice: while it's personal. Left as it was by a locked year: while it isn't business.
                return isset($still[$key]) && ($e['why'] !== 'personal' || $still[$key] === 'personal');
            }
            if (! preg_match('/^(tx|exp):/', (string) $e['ref'])) {
                return isset($still[$key]);
            }
            $onJob = ($lines[$e['ref']] ?? collect())->filter(fn (Allocation $a) => (int) $a->work_job_id === (int) $e['job_id']);
            if ($onJob->contains('kind', 'business_expense')) {
                return false;
            }

            // Listed with its receipt: while the receipt is on the job. Otherwise: while the cost is on the job.
            return isset($e['doc']) ? (int) ($docJobs[(int) $e['doc']] ?? 0) === (int) $e['job_id'] : $onJob->isNotEmpty();
        }, ARRAY_FILTER_USE_BOTH));
    }

    /**
     * After a decision of yours on a payment or expense: a part you made personal that still carries a job, with no
     * business part on that job, is kept as you said, and listed for you as a possible mismatch (a cost on a job is a
     * business expense, your rule). Money in never is.
     */
    public static function flagPersonalOnJob(BankTransaction|ManualExpense $source): void
    {
        if ((int) $source->amount_pence > 0) {
            return;
        }
        $lines = $source->allocations()->get();
        foreach ($lines->filter(fn (Allocation $a) => $a->kind === 'personal' && $a->work_job_id !== null)->pluck('work_job_id')->unique() as $jobId) {
            if (! $lines->contains(fn (Allocation $a) => $a->kind === 'business_expense' && (int) $a->work_job_id === (int) $jobId)) {
                self::flag(self::ref($source), (int) $jobId, 'personal', self::costWords($source));
            }
        }
    }

    /**
     * Whether a stay's payment's lines are what linking it to a job wrote (its job_link_restores row still says so),
     * rather than a decision you made on the payment itself: a share of yours that the link only put on the job is yours.
     *
     * @param  Collection<int, Allocation>  $allocations
     */
    public static function wroteForLink(TravelItem $item, BankTransaction $payment, Collection $allocations): bool
    {
        $now = Lines::from($allocations);
        foreach (JobLinkRestore::query()->whereIn('subject_ref', ['travel:'.$item->id, 'tx:'.$payment->id])->get() as $row) {
            if (str_starts_with($row->subject_ref, 'travel:') ? ($row->after['payment']['lines'] ?? null) === $now
                : ($row->after === $now && ! collect($row->before ?? [])->contains(fn (array $l) => $l['kind'] === 'business_expense' && ! empty($l['confirmed'])))) {
                return true;
            }
        }

        return false;
    }

    /** A payment or expense in a few words, for the list: who or what, and how much. */
    public static function costWords(BankTransaction|ManualExpense $source): string
    {
        return ($source instanceof BankTransaction ? ($source->counterparty ?: $source->description) : $source->description).' · '.Money::format(abs((int) $source->amount_pence));
    }

    // ---------------------------------------------------------------- helpers

    /** The cost's ref: tx:12 or exp:3. */
    public static function ref(BankTransaction|ManualExpense $source): string
    {
        return ($source instanceof BankTransaction ? 'tx:' : 'exp:').$source->id;
    }

    /** A stay or journey in a few words, for the list. */
    public static function travelWords(TravelItem $item): string
    {
        return (TravelItem::KINDS[$item->kind] ?? 'Travel').': '.($item->kind === 'hotel' ? ($item->place ?: $item->provider) : $item->provider).' on '.$item->starts_on->format('j M Y');
    }

    /** The category a stay's or journey's kind goes to (TravelItem::CATEGORY). */
    public static function travelCategory(TravelItem $item): ?int
    {
        $id = Category::query()->where('code', TravelItem::CATEGORY[$item->kind] ?? 'travel_local')->value('id');

        return $id === null ? null : (int) $id;
    }

    /**
     * Lines as remembered: what each said, whether it was confirmed, and who made it.
     *
     * @param  Collection<int, Allocation>  $allocations
     * @return list<array<string, mixed>>
     */
    private static function snapshot(Collection $allocations): array
    {
        $plain = Lines::from($allocations);
        $sorted = $allocations->sortBy('id')->values();

        return array_map(fn (array $l, int $i) => $l + ['confirmed' => $sorted[$i]->confirmed_at !== null || $sorted[$i]->is_manual, 'decided_by' => (string) $sorted[$i]->decided_by,
            'rule_id' => $sorted[$i]->merchant_rule_id !== null ? (int) $sorted[$i]->merchant_rule_id : null],
            $plain, array_keys($plain));
    }

    /**
     * Lines without their jobs: what a link that only puts a cost on a job leaves as it was.
     *
     * @param  list<array<string, mixed>>  $lines
     * @return list<array<string, mixed>>
     */
    private static function withoutJobs(array $lines): array
    {
        return array_map(fn (array $l) => array_diff_key($l, ['work_job_id' => true, 'note' => true]), array_values($lines));
    }

    /** Whether it's a business expense on the job already. */
    private function onJobAsBusiness(BankTransaction|ManualExpense $source, int $jobId): bool
    {
        return $source->allocations()->where('kind', 'business_expense')->where('work_job_id', $jobId)->exists();
    }

    /**
     * The job comes off its lines, everything else as you set it (a locked year, or an Expend suggestion, is left).
     */
    private function takeOffJob(BankTransaction|ManualExpense $source, int $jobId, string $reason): void
    {
        $lines = $source->allocations()->get();
        if (! $lines->contains(fn (Allocation $a) => (int) $a->work_job_id === $jobId) || $this->locked($this->writer->taxYearOf($source))
            || ! $lines->contains(fn (Allocation $a) => $a->is_manual || $a->confirmed_at !== null)) {
            return;
        }
        $want = array_map(fn (array $l) => $l['work_job_id'] === $jobId ? ['work_job_id' => null] + $l : $l, Lines::from($lines));
        $this->writer->decide($source, $want, 'you', true, $reason);
    }

    private static function remember(string $ref, int $jobId, array $before, array $after, string $by): void
    {
        JobLinkRestore::query()->updateOrCreate(['subject_ref' => $ref, 'work_job_id' => $jobId], ['before' => $before, 'after' => $after, 'by' => $by]);
    }

    /**
     * Put lines back as remembered: a decision (yours, or one you confirmed) is written again as yours; undecided or an
     * open suggestion goes back to undecided (the suggestion is made again by the next pass, if it still fits).
     */
    private function restoreLines(BankTransaction|ManualExpense $source, array $before, string $reason): void
    {
        $decided = array_filter($before, fn (array $l) => ! empty($l['confirmed']));
        if ($before === [] || $decided === []) {
            if ($source->allocations()->exists()) {
                $this->writer->clear($source, $reason, 'you');
            }

            return;
        }
        $lines = array_map(fn (array $l) => array_diff_key($l, ['confirmed' => true, 'decided_by' => true, 'rule_id' => true]), $before);
        // A rule's decision you allowed goes back as the rule's (so undoing the rule still clears it), not as yours.
        $makers = array_values(array_unique(array_column($before, 'decided_by')));
        $ruleId = $before[0]['rule_id'] ?? null;
        if ($makers === ['rule'] && $ruleId !== null && MerchantRule::query()->whereKey($ruleId)->exists()) {
            $this->writer->clear($source, $reason, 'you');
            if ($this->writer->decide($source, $lines, 'rule', true, $reason, (int) $ruleId)) {
                return;
            }
        }
        $this->writer->decide($source, $lines, 'you', true, $reason);
    }

    private static function unlinkReason(WorkJob|int $job): string
    {
        $title = $job instanceof WorkJob ? $job->title : (WorkJob::query()->whereKey($job)->value('title') ?? 'the job');

        return 'Taken off '.$title.': back to how it was before it was linked';
    }

    /**
     * The category for a cost made business: its stay's or journey's, else what you usually decide for the merchant
     * (Categoriser, from your own decisions first). Null when nothing says: you're asked, never guessed.
     */
    private function categoryFor(BankTransaction|ManualExpense $source): ?int
    {
        if ($source instanceof BankTransaction && ($travel = TravelItem::query()->where('bank_transaction_id', $source->id)->first())) {
            return self::travelCategory($travel);
        }
        try {
            $words = $source instanceof BankTransaction ? (string) ($source->counterparty ?: $source->description) : (string) $source->description;
            $date = CarbonImmutable::parse($source instanceof BankTransaction ? $source->effectiveDate() : $source->spent_on);
            $p = app(Categoriser::class)->preview($words, (int) $source->amount_pence, $date);
        } catch (Throwable $e) {
            report($e);

            return null;
        }

        if ($p !== null && $p['kind'] === 'business_expense' && $p['category_id'] !== null) {
            return (int) $p['category_id'];
        }
        // Travel that has only a statement line (a train, a taxi, parking): its kind by name, the same list the
        // matcher puts on job days (Matching\Suggester::TRAVEL_PATTERNS).
        foreach (Suggester::TRAVEL_PATTERNS as $code => $pattern) {
            if (preg_match($pattern, $words) && ($id = Category::query()->where('code', $code)->where('kind', 'expense')->value('id'))) {
                return (int) $id;
            }
        }

        return null;
    }

    /**
     * The costs a receipt is firmly tied to: what its phone entry (or one of its email's parts') was added as.
     *
     * @return list<BankTransaction|ManualExpense>
     */
    public static function costsOf(Document $document): array
    {
        $ids = [$document->id, ...$document->children()->pluck('id')->all()];
        $out = [];
        foreach (QuickEntry::query()->whereIn('document_id', $ids)->whereIn('status', ['added', 'attached'])->get() as $entry) {
            $source = $entry->status === 'added' ? $entry->manualExpense : $entry->bankTransaction;
            if ($source !== null) {
                $out[self::ref($source)] = $source;
            }
        }

        return array_values($out);
    }

    private function locked(string $label): bool
    {
        return (bool) TaxYear::query()->where('label', $label)->first()?->isLocked();
    }

    private function assertOpen(BankTransaction|ManualExpense $source): void
    {
        $label = $this->writer->taxYearOf($source);
        if ($this->locked($label)) {
            throw new InvalidArgumentException("Tax year {$label} is locked. Unlock it (with a reason) before changing anything in it.");
        }
    }
}
