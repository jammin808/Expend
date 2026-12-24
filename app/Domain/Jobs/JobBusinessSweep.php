<?php

namespace App\Domain\Jobs;

use App\Domain\Ledger\AllocationWriter;
use App\Domain\Travel\TravelMatcher;
use App\Models\Allocation;
use App\Models\AuditEvent;
use App\Models\BankTransaction;
use App\Models\Document;
use App\Models\ManualExpense;
use App\Models\QuickEntry;
use App\Models\TaxYear;
use App\Models\TravelItem;
use App\Models\WorkJob;
use App\Support\Money;
use App\Support\UkTaxYear;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Your rule for costs linked before it (Dec 2026): "a cost linked to a job is a business expense", once, for what's
 * already linked (the job_business backfill; by hand ledger:job-business, a dry run, --apply).
 *
 *  - Stays and journeys you linked to a job and haven't decided, or decided personal before you linked them, are
 *    decided Business on the job, with their payment (JobCostRule::linkedTravel, as Expend: travel.decided actor system,
 *    the payment as an automatic decision you allowed). What they were is remembered, so taking one off the job puts it
 *    back. A stay whose link and personal decision came together, or the personal decision after the link, is yours:
 *    kept, and listed as a possible mismatch. So is one whose payment you decided as personal yourself.
 *  - Ledger lines (bank lines and hand-added expenses) on a job are already business costs, or suggestions (which
 *    change nothing until you accept them). A line you decided or confirmed as personal (or a transfer, a loan…) that
 *    still carries a job is yours: kept, and listed.
 *  - A phone entry on a job you said isn't a business cost: kept, and listed.
 *  - A locked tax year never changes (by the payment's year, else the stay's first day's): listed.
 *  - Mileage trips need no step: every trip recorded before the rule has no decision, which counts as it always did
 *    (MileageTrip::counts), so there's nothing to switch and nothing to list.
 *
 * What's listed is kept in settings job_costs_to_check (JobCostRule::flag) and shown on the to-do list, under "Records
 * to tidy", until it's a business expense or you mark it not relevant. Idempotent: what it changed is a business
 * expense, so it's never picked again, and listing again changes nothing. Works through each kind in id order, $limit
 * at a time, keeping its place in settings job_business_backfill_after.
 */
final class JobBusinessSweep
{
    public function __construct(private JobCostRule $rule) {}

    /**
     * @param  array{travel?:int, lines?:int, quick?:int, docs?:int}  $after  where each kind got to
     * @param  (callable(string): void)|null  $say  each change or listing, in words
     * @return array{changed:int, listed:int, after:array{travel:int, lines:int, quick:int, docs:int}, done:bool}
     */
    public function run(bool $apply, array $after = [], int $limit = 500, ?callable $say = null): array
    {
        $limit = max(1, $limit);
        $after = ['travel' => (int) ($after['travel'] ?? 0), 'lines' => (int) ($after['lines'] ?? 0), 'quick' => (int) ($after['quick'] ?? 0), 'docs' => (int) ($after['docs'] ?? 0)];
        $say ??= fn (string $line) => null;
        $changed = 0;
        $listed = 0;
        $done = true;
        $locked = TaxYear::query()->whereNotNull('locked_at')->pluck('label')->flip();
        $list = function (string $ref, int $jobId, string $why, string $what, ?string $year = null, ?int $doc = null) use ($apply, $say, &$listed) {
            $listed++;
            $say(($apply ? 'Listed' : 'Would list').": {$what} on job {$jobId}: kept, because ".JobCostRule::WHY[$why].($year ? " ({$year})" : '').'.');
            if ($apply) {
                JobCostRule::flag($ref, $jobId, $why, $what, $year, $doc);
            }
        };

        // 1. Stays and journeys you linked to a job, undecided or decided personal.
        $items = TravelItem::query()->with(['transaction.allocations', 'job'])->where('job_linked_by', 'you')->whereNotNull('work_job_id')
            ->where('status', '!=', 'cancelled')->where(fn ($q) => $q->whereNull('decision')->orWhere('decision', 'personal'))
            ->where('id', '>', $after['travel'])->orderBy('id')->limit($limit)->get();
        $done = $done && $items->count() < $limit;
        foreach ($items as $item) {
            $after['travel'] = (int) $item->id;
            $job = $item->job;
            if (! $job instanceof WorkJob) {
                continue;
            }
            $what = JobCostRule::travelWords($item);
            $ref = 'travel:'.$item->id;
            $payment = $item->transaction;
            $year = $payment ? (string) $payment->tax_year : UkTaxYear::fromDate($item->starts_on)->label();
            if ($item->decision === 'personal' && ! self::linkedAfterDecided($item, (int) $job->id)) {
                $list($ref, (int) $job->id, 'personal', $what);

                continue;
            }
            // A decision on the payment itself (not what the stay's own personal decision wrote on it, which goes with
            // the stay) that isn't a business cost: yours, kept.
            $decided = $payment?->allocations->filter(fn (Allocation $a) => $a->is_manual || $a->confirmed_at !== null);
            if ($decided && $decided->isNotEmpty() && ! $decided->contains('kind', 'business_expense') && ! TravelMatcher::stayWrote($item, $payment->allocations)) {
                $list($ref, (int) $job->id, 'paid_personal', $what);

                continue;
            }
            if (isset($locked[$year])) {
                $list($ref, (int) $job->id, 'locked', $what, $year);

                continue;
            }
            if ($this->rule->someNightsOff($item)) {
                $list($ref, (int) $job->id, 'nights', $what);

                continue;
            }
            $say(($apply ? 'Made business' : 'Would make business').": {$what} on {$job->title}".($payment ? ' (and its payment of '.Money::format(abs((int) $payment->amount_pence)).')' : '').'.');
            $changed++;
            if ($apply) {
                try {
                    DB::transaction(fn () => $this->rule->linkedTravel($item, $job, 'system'));
                } catch (Throwable $e) {
                    report($e);
                    $changed--;
                }
            }
        }

        // 2. Ledger lines on a job that aren't a business cost, and are yours: kept, and listed.
        $lines = Allocation::query()->whereNotNull('work_job_id')->whereNotIn('kind', ['business_expense', 'business_income'])
            ->where('id', '>', $after['lines'])->orderBy('id')->limit($limit)->get();
        $done = $done && $lines->count() < $limit;
        $business = $lines->isEmpty() ? collect() : Allocation::query()->where('kind', 'business_expense')
            ->where(fn ($q) => $q->whereIn('bank_transaction_id', $lines->pluck('bank_transaction_id')->filter()->all() ?: [0])
                ->orWhereIn('manual_expense_id', $lines->pluck('manual_expense_id')->filter()->all() ?: [0]))
            ->get(['bank_transaction_id', 'manual_expense_id', 'work_job_id'])
            ->map(fn (Allocation $a) => ($a->bank_transaction_id ? 'tx:'.$a->bank_transaction_id : 'exp:'.$a->manual_expense_id).'|'.$a->work_job_id)->flip();
        foreach ($lines as $line) {
            $after['lines'] = (int) $line->id;
            if (! $line->is_manual && $line->confirmed_at === null) {
                continue; // a suggestion: nothing changes until you accept it
            }
            $ref = $line->bank_transaction_id ? 'tx:'.$line->bank_transaction_id : 'exp:'.$line->manual_expense_id;
            if (isset($business[$ref.'|'.$line->work_job_id])) {
                continue; // the personal part of a cost that's part business on this job
            }
            $source = $line->bank_transaction_id ? BankTransaction::query()->find($line->bank_transaction_id) : ManualExpense::query()->find($line->manual_expense_id);
            if ($source === null || (int) $source->amount_pence > 0) {
                continue; // money in is never a cost
            }
            $list($ref, (int) $line->work_job_id, $line->kind === 'personal' ? 'personal' : 'other_kind', JobCostRule::costWords($source));
        }

        // 3. Phone entries on a job you said aren't a business cost.
        $entries = QuickEntry::query()->where('status', 'set_aside')->whereNotNull('work_job_id')->where('id', '>', $after['quick'])->orderBy('id')->limit($limit)->get();
        $done = $done && $entries->count() < $limit;
        foreach ($entries as $entry) {
            $after['quick'] = (int) $entry->id;
            $list('quick:'.$entry->id, (int) $entry->work_job_id, 'set_aside', trim(($entry->what ?: 'An expense from your phone').' on '.$entry->spent_on?->format('j M Y')));
        }

        // 4. Receipts you linked to a job: the cost each is firmly tied to (JobCostRule::costsOf).
        $documents = Document::query()->where('job_linked_by', 'you')->whereNotNull('work_job_id')->where('id', '>', $after['docs'])
            ->with('job')->orderBy('id')->limit($limit)->get();
        $done = $done && $documents->count() < $limit;
        foreach ($documents as $document) {
            $after['docs'] = (int) $document->id;
            $job = $document->job;
            if (! $job instanceof WorkJob) {
                continue;
            }
            foreach (JobCostRule::costsOf($document) as $source) {
                $ref = JobCostRule::ref($source);
                $lines = $source->allocations()->get();
                if ((int) $source->amount_pence > 0 || $lines->contains(fn (Allocation $a) => $a->kind === 'business_expense' && (int) $a->work_job_id === (int) $job->id)) {
                    continue; // money in, or a business expense on the job already
                }
                $what = JobCostRule::costWords($source);
                $year = app(AllocationWriter::class)->taxYearOf($source);
                if (isset($locked[$year])) {
                    $list($ref, (int) $job->id, 'locked', $what, $year, (int) $document->id);

                    continue;
                }
                $decided = $lines->filter(fn (Allocation $a) => $a->is_manual || $a->confirmed_at !== null);
                if ($decided->contains('kind', 'business_expense')) {
                    continue; // a business expense already (its job is yours to set)
                }
                if ($decided->contains(fn (Allocation $a) => $a->kind !== 'personal')) {
                    $list($ref, (int) $job->id, 'other_kind', $what, null, (int) $document->id);

                    continue;
                }
                if ($decided->isNotEmpty() && ! self::receiptLinkedAfterDecided($document, $source, (int) $job->id)) {
                    $list($ref, (int) $job->id, 'personal', $what, null, (int) $document->id);

                    continue;
                }
                $plan = $this->rule->plan($source, $lines, $job);
                if ($plan['status'] === 'needs_category') {
                    $list($ref, (int) $job->id, 'needs_category', $what, null, (int) $document->id);

                    continue;
                }
                if ($plan['status'] !== 'change') {
                    continue;
                }
                $say(($apply ? 'Made business' : 'Would make business').": {$what} (its receipt is on {$job->title}).");
                $changed++;
                if ($apply) {
                    try {
                        DB::transaction(fn () => $this->rule->linkCostBySystem($source, $job));
                    } catch (Throwable $e) {
                        report($e);
                        $changed--;
                    }
                }
            }
        }

        return ['changed' => $changed, 'listed' => $listed, 'after' => $after, 'done' => $done];
    }

    /**
     * Whether you linked the receipt to this job after you last decided its cost: the receipt's latest link onto the
     * job (document.job_linked, or a change on its page) is later in the history than the cost's latest decision.
     */
    private static function receiptLinkedAfterDecided(Document $document, BankTransaction|ManualExpense $source, int $jobId): bool
    {
        $linked = AuditEvent::query()->where('subject_type', 'Document')->where('subject_id', $document->id)
            ->whereIn('action', ['document.job_linked', 'document.updated'])->orderByDesc('id')->get(['id', 'after'])
            ->first(fn (AuditEvent $e) => (int) (($e->after ?? [])['work_job_id'] ?? 0) === $jobId);
        $decided = AuditEvent::query()->where('subject_type', class_basename($source))->where('subject_id', $source->id)
            ->whereIn('action', ['allocation.decided', 'allocation.confirmed', 'manual_expense.created'])->max('id');

        return $linked !== null && ($decided === null || (int) $linked->id > (int) $decided);
    }

    /**
     * Whether you linked the stay to this job after you last decided it: the link (travel.job_linked onto the job) is
     * later in its history than its decision (travel.decided). A personal decision made with the job, or after it, is
     * yours to keep.
     */
    private static function linkedAfterDecided(TravelItem $item, int $jobId): bool
    {
        $events = AuditEvent::query()->where('subject_type', 'TravelItem')->where('subject_id', $item->id)
            ->whereIn('action', ['travel.job_linked', 'travel.decided'])->orderByDesc('id')->get(['id', 'action', 'after']);
        $decided = $events->firstWhere('action', 'travel.decided');
        $linked = $events->first(fn (AuditEvent $e) => $e->action === 'travel.job_linked' && (int) (($e->after ?? [])['work_job_id'] ?? 0) === $jobId);

        return $linked !== null && ($decided === null || $linked->id > $decided->id);
    }
}
