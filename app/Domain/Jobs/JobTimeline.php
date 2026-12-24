<?php

namespace App\Domain\Jobs;

use App\Domain\Clients\ClientIds;
use App\Domain\Income\IncomeText;
use App\Domain\Intel\Cycle\CycleContext;
use App\Domain\Intel\Detectors\JobCloseout;
use App\Domain\Invoices\ChaseLadder;
use App\Domain\Invoices\InvoicePayments;
use App\Domain\Invoices\MailEvents;
use App\Domain\Tax\MileageCalculator;
use App\Domain\Todo\Fingerprints;
use App\Domain\Todo\TodoList;
use App\Http\Controllers\InvoiceController;
use App\Http\Controllers\JobController;
use App\Http\Controllers\JobFinderController;
use App\Models\Allocation;
use App\Models\Client;
use App\Models\Document;
use App\Models\DocumentArrival;
use App\Models\DocumentFact;
use App\Models\Invoice;
use App\Models\InvoiceEmail;
use App\Models\JobDay;
use App\Models\MailEvent;
use App\Models\PoRequest;
use App\Models\TodoDismissal;
use App\Models\TravelItem;
use App\Models\WorkJob;
use App\Support\Money;
use App\Support\UkTaxYear;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Throwable;

/**
 * A job's timeline (the job page's Timeline tab, docs/mail-and-calendar.md §2G): everything linked to the job as one
 * dated list, oldest first, each row with who linked it and what tapping it opens, and on top what's expected but
 * missing, by the very rules the to-do list uses (so the two always agree): no PO (TodoList::withoutPo), the job's own
 * item ("Is it done?", its invoice to make or check, or for a client who pays without an invoice "hasn't paid yet"
 * after 45 days: TodoList::jobItems' rules, amber 14 days after the finish), not paid by the due date
 * (ChaseLadder::overdue with something still to come, in the to-do list's words for each case), short of the PO or
 * costs not charged (JobCloseout, the to-do list's closeout: item) and a paid stay with no bank line. A snoozed or "not
 * relevant" one shows grey with no buttons.
 *
 * Only reads: no save, no setting, no audit, no Gmail, Calendar or Telegram call. It reads the existing statics rather
 * than copying their queries (JobFinderController::calendarFor, JobController::finds/line/travelNear,
 * InvoiceController::rows, InvoicePayments::received, MileageCalculator::forYear), and stage M's tables through their
 * models (an empty table simply gives no rows of that kind). Each payment is listed once (payments()). Buttons are the
 * existing ones: Link (POST jobs/{job}/links, saying the item was on no job when offered, so a stale one is refused), a
 * find's Link and Not this job (POST job-finds/{id}/accept|reject), Decide (the item drawer), and to-do presses with
 * their fingerprints (Fingerprints::attach, as InvoiceController::lateCosts). ChaseLadder::make is never called here:
 * a reminder stays on the invoice's page.
 */
final class JobTimeline
{
    /**
     * At most this many rows: the oldest are cut first, never one with a button (Link, Not this job, Decide), and the
     * page says how many older ones aren't shown. What's expected but missing is apart, and never cut.
     */
    public const MAX_ROWS = 300;

    /** A document gives at most this many dates it mentions, one row each. */
    public const MENTIONS = 5;

    /** "Not invoiced" turns from grey to amber this many days after the job finished. */
    public const AMBER_DAYS = 14;

    /** A paid stay or journey with no bank line is missing this many days after it ended. */
    public const NO_BANK_DAYS = 7;

    private const TZ = 'Europe/London';

    /** On one day, the rows in this order (each kind by its time): the day's plan first, then what came and went. */
    private const ORDER = ['calendar', 'day', 'travel', 'document', 'mention', 'arrival', 'mail', 'po_request', 'email', 'invoice', 'money', 'mileage', 'find'];

    /** The decisions that make a stay or journey a cost you paid (never the client's booking, never personal). */
    private const PAID_DECISIONS = ['business', 'mixed', 'recharge'];

    /**
     * The timeline: its rows, what's expected but missing, how many older rows aren't shown (cut, 0 when none), and
     * today in the UK.
     *
     * @return array{rows: list<array<string, mixed>>, missing: list<array<string, mixed>>, cut: int, today: string}
     */
    public static function for(WorkJob $job): array
    {
        $job->loadMissing(['client', 'days']);
        $invoices = Invoice::query()->where('work_job_id', $job->id)->orderBy('id')->get();
        $finds = collect(JobController::finds($job))->where('status', 'possible')->values();

        $rows = [
            ...self::calendar($job, $finds),
            ...self::days($job),
            ...self::documents($job),
            ...self::travel($job, $finds),
            ...self::money($job),
            ...self::invoices($invoices),
            ...self::payments($job, $invoices),
            ...self::emails($invoices),
            ...self::mileage($job),
            ...self::finds($job, $finds),
            ...self::arrivals($job),
            ...self::mail($invoices),
            ...self::poRequests($job),
        ];
        $order = array_flip(self::ORDER);
        usort($rows, fn (array $a, array $b) => [$a['date'], $order[$a['kind']] ?? 99, $a['time'] ?? '', $a['key']]
            <=> [$b['date'], $order[$b['kind']] ?? 99, $b['time'] ?? '', $b['key']]);
        [$rows, $cut] = self::cap($rows);

        return ['rows' => $rows, 'missing' => self::missing($job, $invoices), 'cut' => $cut, 'today' => CarbonImmutable::now(self::TZ)->format('Y-m-d')];
    }

    /**
     * The rows kept, oldest first, and how many were left out: every row with a button, and the newest of the rest up
     * to MAX_ROWS in all.
     *
     * @param  list<array<string, mixed>>  $rows  sorted, oldest first
     * @return array{0: list<array<string, mixed>>, 1: int}
     */
    private static function cap(array $rows): array
    {
        if (count($rows) <= self::MAX_ROWS) {
            return [$rows, 0];
        }
        $room = max(0, self::MAX_ROWS - count(array_filter($rows, fn (array $r) => $r['actions'] !== [])));
        $kept = [];
        $cut = 0;
        foreach (array_reverse($rows) as $r) {
            if ($r['actions'] !== []) {
                $kept[] = $r;
            } elseif ($room > 0) {
                $kept[] = $r;
                $room--;
            } else {
                $cut++;
            }
        }

        return [array_reverse($kept), $cut];
    }

    /** "linked by you", "linked by AI (checked)", "linked automatically", as the job page says it. */
    public static function byWords(?string $by): ?string
    {
        return match ($by) {
            null, '' => null,
            'you' => 'linked by you',
            'ai' => 'linked by AI (checked)',
            default => 'linked automatically',
        };
    }

    /**
     * Calendar entries on and around the job's days (JobFinderController::calendarFor, as the Details tab lists them):
     * linked ones, and possible ones (not linked, not another job's, not marked not a job, and not a hotel or flight
     * Google copied from Gmail, which is never a job) with Link. Link says the entry was on no job when it was offered,
     * so it's refused if it's been put on another job since. One the job's search offered as a possible find is left to
     * that row, which has Not this job too.
     *
     * @param  Collection<int, array<string, mixed>>  $finds  the possible finds
     */
    private static function calendar(WorkJob $job, Collection $finds): array
    {
        $offered = $finds->where('type', 'calendar')->pluck('ref')->map(fn ($r) => (string) $r)->flip();
        $out = [];
        foreach (JobFinderController::calendarFor($job) as $e) {
            $possible = ! $e['linked'];
            if ($possible && ($e['other_job'] || $e['not_job'] || ($e['from_gmail'] ?? false) || isset($offered[$e['key']]))) {
                continue;
            }
            $out[] = self::row('cal:'.$e['key'], 'calendar', $e['date'], [
                'time' => $e['time'] ? substr($e['time'], 0, 5) : null,
                'title' => $e['summary'] ?: '(no title)',
                'detail' => self::join([$e['time'], $e['location']]),
                'by' => $possible ? null : self::byWords($e['by']),
                'state' => $possible ? 'possible' : 'linked',
                'open' => ['href' => self::calendarHref($e['key'], $e['date'], $possible ? $job->id : null)],
                'why' => ! $possible && $e['by'] !== 'you' ? 'cal:'.$e['key'] : null,
                'actions' => $possible ? [['kind' => 'link_calendar', 'label' => 'Link', 'key' => $e['key'], 'date' => $e['date'], 'seen_job_id' => null]] : [],
            ]);
        }

        return $out;
    }

    /** The calendar page with the entry open (as Jobs\CandidateText::link builds it), and the job it may be part of. */
    private static function calendarHref(string $key, string $date, ?int $job): string
    {
        return '/jobs/calendar?'.http_build_query(array_filter(['entry' => $key, 'job' => $job, 'm' => substr($date, 0, 7)]));
    }

    /** The job's days, each with where it came from. */
    private static function days(WorkJob $job): array
    {
        return $job->days->sortBy(fn (JobDay $d) => $d->on_date->format('Y-m-d'))->values()->map(function (JobDay $d) {
            $start = $d->start_time ? substr((string) $d->start_time, 0, 5) : null;
            $end = $d->end_time ? substr((string) $d->end_time, 0, 5) : null;

            return self::row('day:'.$d->id, 'day', $d->on_date->format('Y-m-d'), [
                'time' => $start,
                'title' => JobDay::KINDS[$d->kind] ?? 'Work',
                'detail' => self::join([$start ? $start.($end ? '–'.$end : '') : null, $d->note]),
                'by' => match (true) {
                    $d->source === 'you' => 'added by you',
                    $d->source === 'range' => 'from the job’s dates',
                    $d->calendar_key !== null => 'from your calendar',
                    default => 'added automatically',
                },
                'state' => 'linked',
                'open' => ['tab' => 'details', 'anchor' => 'days'],
            ]);
        })->all();
    }

    /**
     * The job's documents on the day each arrived, and each date one mentions as a row of its own pointing back (at
     * most MENTIONS per document, one per date).
     */
    private static function documents(WorkJob $job): array
    {
        $documents = Document::query()->where('work_job_id', $job->id)->whereNull('parent_id')->orderBy('id')
            ->get(['id', 'original_name', 'email_subject', 'kind', 'received_at', 'created_at', 'job_linked_by']);
        $facts = DocumentFact::query()->where('work_job_id', $job->id)->whereNotNull('on_date')
            ->with('document:id,parent_id,original_name,email_subject,job_linked_by')->orderBy('on_date')->orderBy('id')
            ->get(['id', 'document_id', 'label', 'field', 'on_date', 'at_time']);

        $out = [];
        $mentions = [];
        foreach ($facts->groupBy('document_id') as $docFacts) {
            foreach ($docFacts->unique(fn (DocumentFact $f) => $f->on_date->format('Y-m-d'))->take(self::MENTIONS) as $f) {
                $doc = $f->document;
                $name = $doc?->email_subject ?: $doc?->original_name;
                $top = $doc?->parent_id ?? $f->document_id;
                $mentions[$top][] = $f->on_date->format('j M').' ('.mb_strtolower((string) ($f->label ?: str_replace('_', ' ', $f->field))).')';
                $out[] = self::row('fact:'.$f->id, 'mention', $f->on_date->format('Y-m-d'), [
                    'time' => $f->at_time ?: null,
                    'title' => trim((string) ($f->label ?: ucfirst(str_replace('_', ' ', $f->field)))),
                    'detail' => $name ? 'In '.$name : null,
                    'by' => self::byWords($doc?->job_linked_by),
                    'state' => 'linked',
                    'open' => ['href' => '/documents/'.$f->document_id],
                ]);
            }
        }
        foreach ($documents as $d) {
            $at = self::local($d->received_at ?? $d->created_at);
            $out[] = self::row('doc:'.$d->id, 'document', $at?->format('Y-m-d') ?? '1970-01-01', [
                'time' => $at?->format('H:i'),
                'title' => $d->email_subject ?: ($d->original_name ?: 'A document'),
                'detail' => self::join([Document::KINDS[$d->kind] ?? null, isset($mentions[$d->id]) ? 'Mentions: '.implode(', ', $mentions[$d->id]) : null]),
                'by' => self::byWords($d->job_linked_by),
                'state' => 'linked',
                'open' => ['href' => '/documents/'.$d->id],
                'why' => $d->job_linked_by && $d->job_linked_by !== 'you' ? 'doc:'.$d->id : null,
            ]);
        }

        return $out;
    }

    /**
     * Stays and journeys linked to the job, and unlinked ones around its dates with Link (JobController::travelNear, as
     * the Details tab lists them). One the job's search offered as a possible find is left to that row.
     *
     * @param  Collection<int, array<string, mixed>>  $finds  the possible finds
     */
    private static function travel(WorkJob $job, Collection $finds): array
    {
        $offered = $finds->where('type', 'travel')->pluck('ref')->map(fn ($r) => (int) $r)->flip();
        $out = [];
        foreach (JobController::travelNear($job) as $t) {
            $linked = $t->work_job_id === $job->id;
            if (! $linked && isset($offered[$t->id])) {
                continue;
            }
            $nights = $t->kind === 'hotel' && $t->ends_on && $t->ends_on->gt($t->starts_on) ? (int) $t->starts_on->diffInDays($t->ends_on) : null;
            $out[] = self::row('travel:'.$t->id, 'travel', $t->starts_on->format('Y-m-d'), [
                'time' => $t->start_time ? substr((string) $t->start_time, 0, 5) : null,
                'title' => (TravelItem::KINDS[$t->kind] ?? 'Travel').': '.$t->provider, 'sub' => $t->kind,
                'detail' => self::join([
                    $t->kind === 'hotel' ? $t->place : trim($t->place.' → '.$t->destination, ' →'),
                    $nights ? $nights.' '.($nights === 1 ? 'night' : 'nights') : null,
                    $t->decision ? (TravelItem::DECISIONS[$t->decision] ?? null) : null,
                ]),
                'amount_minor' => $t->amount_minor, 'currency' => $t->currency ?: 'GBP',
                'by' => $linked ? self::byWords($t->job_linked_by) : null,
                'state' => $linked ? 'linked' : 'possible',
                'open' => ['href' => '/travel?year='.UkTaxYear::fromDate($t->starts_on)->label()],
                'why' => $linked && $t->job_linked_by && $t->job_linked_by !== 'you' ? 'travel:'.$t->id : null,
                'actions' => $linked ? [] : [['kind' => 'link_travel', 'label' => 'Link', 'id' => $t->id, 'seen_job_id' => null]],
            ]);
        }

        return $out;
    }

    /** The job's bank lines and expenses (JobController::line, with who linked each), each opening the item drawer. */
    private static function money(WorkJob $job): array
    {
        $allocations = Allocation::query()->where('work_job_id', $job->id)->with(['category', 'transaction.account', 'manualExpense'])->get()
            ->filter(fn (Allocation $a) => $a->transaction || $a->manualExpense);
        $out = [];
        foreach ($allocations as $a) {
            $l = JobController::line($a);
            $part = $l['payment_pence'] !== $l['amount_pence'] ? 'part of '.Money::format(abs((int) $l['payment_pence'])) : null;
            $out[] = self::row('line:'.$a->id, 'money', (string) $l['date'], [
                'time' => $l['time'] ? substr((string) $l['time'], 0, 5) : null,
                'title' => (string) $l['description'],
                'detail' => self::join([$l['category'], $l['source'] === 'bank' ? 'Bank' : 'Expense', $part]),
                'amount_minor' => (int) $l['amount_pence'], 'currency' => 'GBP', 'signed' => true,
                'by' => $l['by'],
                'state' => 'linked',
                'open' => ['drawer' => ['source' => $l['source'], 'id' => (int) $l['source_id']]],
                'why' => $a->decided_by !== 'you' ? ($l['source'] === 'bank' ? 'tx:' : 'exp:').$l['source_id'] : null,
            ]);
        }

        return $out;
    }

    /**
     * Each invoice: a draft on the day it was made; an issued one when issued, sent and due, with its state as the lists
     * say it (InvoiceController::rows). What was paid towards it is payments()'s.
     *
     * @param  Collection<int, Invoice>  $invoices
     */
    private static function invoices(Collection $invoices): array
    {
        $listed = InvoiceController::rows($invoices)->keyBy('id');
        // What came in and went back for each, for the due row's words (money paid back isn't "still to come").
        $received = InvoicePayments::received($invoices);
        $out = [];
        foreach ($invoices as $i) {
            $r = $listed[$i->id];
            $currency = $i->currency ?: 'GBP';
            $open = ['href' => '/invoices/'.$i->id];
            if ($i->status === 'draft') {
                $at = self::local($i->created_at);
                $out[] = self::row('inv:'.$i->id.':draft', 'invoice', $at?->format('Y-m-d') ?? '1970-01-01', [
                    'title' => 'Draft invoice', 'sub' => 'draft', 'detail' => 'Not issued yet', 'amount_minor' => (int) $i->total_minor, 'currency' => $currency,
                    'by' => 'made when you asked', 'state' => 'linked', 'open' => $open,
                ]);

                continue;
            }
            $number = $i->number ?: 'Invoice';
            $issued = $i->issue_date?->format('Y-m-d') ?? self::local($i->issued_at ?? $i->created_at)?->format('Y-m-d') ?? '1970-01-01';
            $out[] = self::row('inv:'.$i->id.':issued', 'invoice', $issued, [
                'title' => $number.' issued', 'sub' => 'issued', 'detail' => self::join([self::stateWords($r), $i->bill_to_name ? 'to '.$i->bill_to_name : null]),
                'amount_minor' => (int) $i->total_minor, 'currency' => $currency, 'by' => 'by you', 'state' => 'linked', 'open' => $open,
            ]);
            if ($i->sent_at !== null) {
                $sent = self::local($i->sent_at);
                $out[] = self::row('inv:'.$i->id.':sent', 'invoice', $sent->format('Y-m-d'), [
                    'time' => $sent->format('H:i'), 'sub' => 'sent', 'title' => 'Sent to '.($i->bill_to_name ?: 'the client'), 'detail' => $number,
                    'by' => 'by you', 'state' => 'linked', 'open' => $open,
                ]);
            }
            if ($i->status !== 'void' && $i->due_date !== null) {
                $out[] = self::row('inv:'.$i->id.':due', 'invoice', $i->due_date->format('Y-m-d'), [
                    'title' => $number.' due', 'sub' => 'due', 'detail' => self::dueWords($r, $received[$i->id] ?? InvoicePayments::EMPTY, $currency),
                    'state' => 'linked', 'open' => $open,
                ]);
            }
        }

        return $out;
    }

    /**
     * What came in (or went back) for the job, each payment once, on the day it came: one naming one of the job's
     * invoices is "Towards" that invoice (a void one too, but only for what names it), and the job's business income
     * naming no invoice is "For this job", never towards an invoice. Confirmed lines only, dated by the bank line's
     * posted date or the expense's own date; a line from a held or undone statement has no date and isn't listed (as
     * InvoicePayments::dated, which counts the job's income towards each of its invoices and so can't list it once).
     *
     * @param  Collection<int, Invoice>  $invoices
     */
    private static function payments(WorkJob $job, Collection $invoices): array
    {
        $ids = $invoices->pluck('id')->map(fn ($id) => (int) $id)->all();
        $lines = Allocation::query()->whereNotNull('confirmed_at')
            ->where(function ($q) use ($ids, $job) {
                if ($ids !== []) {
                    $q->whereIn('invoice_id', $ids);
                }
                $q->orWhere(fn ($q) => $q->whereNull('invoice_id')->where('kind', 'business_income')->where('work_job_id', $job->id));
            })
            ->with(['transaction:id,posted_on', 'manualExpense:id,spent_on'])->orderBy('id')
            ->get(['id', 'bank_transaction_id', 'manual_expense_id', 'invoice_id', 'work_job_id', 'kind', 'amount_pence', 'confirmed_at']);
        $byId = $invoices->keyBy('id');
        $out = [];
        foreach ($lines as $a) {
            $on = $a->transaction?->posted_on ?? ($a->bank_transaction_id ? null : $a->manualExpense?->spent_on);
            $amount = (int) $a->amount_pence;
            if ($on === null || $amount === 0) {
                continue;
            }
            $invoice = $a->invoice_id !== null ? $byId->get((int) $a->invoice_id) : null;
            $number = $invoice ? ($invoice->number ?: 'the invoice').($invoice->status === 'void' ? ' (void)' : '') : null;
            $out[] = self::row(($invoice ? 'inv:'.$invoice->id : 'job:'.$job->id).':paid:'.$a->id, 'invoice', $on->format('Y-m-d'), [
                'title' => Money::format(abs($amount)).($amount < 0 ? ' paid back' : ' paid'), 'sub' => 'paid',
                'detail' => $invoice ? ($amount < 0 ? 'Against ' : 'Towards ').$number : 'For this job',
                'amount_minor' => $amount, 'currency' => 'GBP', 'signed' => true, 'state' => 'linked',
                'open' => $invoice ? ['href' => '/invoices/'.$invoice->id]
                    : ['drawer' => ['source' => $a->bank_transaction_id ? 'bank' : 'manual', 'id' => (int) ($a->bank_transaction_id ?? $a->manual_expense_id)]],
            ]);
        }

        return $out;
    }

    /** An issued invoice's state, as the lists say it. */
    /**
     * The due row's words: what's still to come, unless you paid money back against it (as the to-do list says, it
     * isn't owed then) or it was paid in another currency (to check), where the state says it.
     *
     * @param  array<string, mixed>  $r  its row from InvoiceController::rows()
     * @param  array<string, mixed>  $received  its row from InvoicePayments::received()
     */
    private static function dueWords(array $r, array $received, string $currency): string
    {
        return match (true) {
            (int) ($received['refunded'] ?? 0) > 0 => 'You paid '.Money::format((int) $received['refunded'], $currency).' back against it',
            $r['state'] === 'check_currency' => self::stateWords($r),
            $r['outstanding_minor'] > 0 => Money::format((int) $r['outstanding_minor'], $currency).' still to come',
            default => self::stateWords($r),
        };
    }

    private static function stateWords(array $r): string
    {
        return match ($r['state']) {
            'paid' => 'Paid',
            'part_paid' => 'Part paid',
            'closed' => 'Closed',
            'check_currency' => 'Paid in another currency: check it',
            'void' => 'Void',
            default => $r['overdue'] ? 'Overdue '.$r['overdue_days'].' '.($r['overdue_days'] === 1 ? 'day' : 'days') : ($r['sent'] ? 'Unpaid' : 'Not sent yet'),
        };
    }

    /**
     * The invoices' emails: reminders sent or waiting in your Gmail drafts, and an invoice's own draft, each opening the
     * invoice's page at its emails (#emails). An invoice that went is already its "Sent to …" row, so its email isn't
     * listed twice.
     *
     * @param  Collection<int, Invoice>  $invoices
     */
    private static function emails(Collection $invoices): array
    {
        if ($invoices->isEmpty()) {
            return [];
        }
        $numbers = $invoices->pluck('number', 'id');
        $out = [];
        foreach (InvoiceEmail::query()->whereIn('invoice_id', $invoices->pluck('id')->all())->whereIn('status', ['sent', 'drafted', 'pending'])->orderBy('id')->get() as $e) {
            if ($e->kind === 'invoice' && $e->status === 'sent') {
                continue;
            }
            $sent = $e->status === 'sent';
            $at = self::local($sent ? ($e->sent_at ?? $e->updated_at) : ($e->drafted_at ?? $e->created_at));
            $what = $e->kind === 'reminder' ? 'Reminder' : 'Invoice';
            $out[] = self::row('email:'.$e->id, 'email', $at?->format('Y-m-d') ?? '1970-01-01', [
                'time' => $at?->format('H:i'),
                'title' => match (true) {
                    $sent => $what.' sent',
                    $e->status === 'pending' => $what.' being put in your Gmail drafts',
                    default => $what.' in your Gmail drafts',
                },
                'detail' => self::join([$numbers[$e->invoice_id] ?? null, $sent ? match ($e->route) {
                    'gmail' => 'from your Gmail', 'mailer' => 'emailed from Expend', default => 'you sent it yourself',
                } : null]),
                'by' => $sent ? 'by you' : 'made by Expend when you pressed',
                'state' => 'linked',
                // The invoice's page at what happened to it (its emails and reminders).
                'open' => ['href' => '/invoices/'.$e->invoice_id.'#emails'],
            ]);
        }

        return $out;
    }

    /** The job's mileage trips (MileageCalculator::forYear, as the Details tab finds them), with what each claims. */
    private static function mileage(WorkJob $job): array
    {
        $years = collect([UkTaxYear::fromDate($job->starts_on)->label(), UkTaxYear::fromDate($job->ends_on)->label()])->unique();
        $out = [];
        foreach ($years as $year) {
            foreach (MileageCalculator::forYear($year)['trips']->where('job.id', $job->id) as $t) {
                $out[] = self::row('trip:'.$t['id'], 'mileage', $t['trip_on'], [
                    'title' => $t['miles'].' miles', 'detail' => trim($t['from_place'].' → '.$t['to_place'], ' →').(($t['decision'] ?? null) === 'personal' ? ' · Personal: not counted' : ''),
                    'amount_minor' => -(int) $t['claim_pence'], 'currency' => 'GBP', 'signed' => true,
                    'by' => 'added by you', 'state' => 'linked', 'open' => ['href' => '/mileage?year='.$year],
                ]);
            }
        }

        return $out;
    }

    /**
     * What the job's search found that may belong (JobController::finds, possible only), with its Link and Not this
     * job; a payment not decided yet has Decide (the item drawer) instead of Link. One with no date sits on the job's
     * first day.
     *
     * @param  Collection<int, array<string, mixed>>  $finds
     */
    private static function finds(WorkJob $job, Collection $finds): array
    {
        $out = [];
        foreach ($finds as $f) {
            $date = $f['date'] ?? $job->starts_on->format('Y-m-d');
            $money = in_array($f['type'], ['payment', 'income'], true);
            $open = match (true) {
                $money => ['drawer' => ['source' => 'bank', 'id' => (int) $f['ref']]],
                $f['type'] === 'document' => ['href' => '/documents/'.$f['ref']],
                $f['type'] === 'invoice' => ['href' => '/invoices/'.$f['ref']],
                $f['type'] === 'travel' => ['href' => '/travel?year='.UkTaxYear::fromDate($date)->label()],
                $f['type'] === 'calendar' => ['href' => self::calendarHref((string) $f['ref'], $date, $job->id)],
                default => null,
            };
            $out[] = self::row('find:'.$f['id'], 'find', $date, [
                'title' => $f['type_label'].': '.$f['label'], 'detail' => $f['detail'],
                'amount_minor' => $f['amount_pence'], 'currency' => $f['currency'] ?: 'GBP', 'signed' => $money,
                'by' => 'found by Expend', 'state' => 'possible', 'open' => $open,
                'actions' => [
                    $f['type'] === 'payment' && ($f['undecided'] ?? false)
                        ? ['kind' => 'find_decide', 'label' => 'Decide', 'id' => (int) $f['ref']]
                        : ['kind' => 'find_accept', 'label' => 'Link', 'id' => (int) $f['id']],
                    ['kind' => 'find_reject', 'label' => 'Not this job', 'id' => (int) $f['id']],
                ],
            ]);
        }

        return $out;
    }

    /** When each of the job's documents arrived, and how (stage M's read log: document_arrivals.observed_at). */
    private static function arrivals(WorkJob $job): array
    {
        $docs = Document::query()->where('work_job_id', $job->id)->pluck('id');
        if ($docs->isEmpty()) {
            return [];
        }
        $out = [];
        foreach (DocumentArrival::query()->whereIn('document_id', $docs->all())->with('document:id,original_name,email_subject')->orderBy('id')->get() as $a) {
            $at = self::local($a->observed_at ?? $a->occurred_at ?? $a->created_at);
            if ($at === null) {
                continue;
            }
            $name = $a->subject ?: ($a->document?->email_subject ?: $a->document?->original_name);
            $out[] = self::row('arrival:'.$a->id, 'arrival', $at->format('Y-m-d'), [
                'time' => $at->format('H:i'), 'sub' => $a->channel,
                'title' => match ($a->channel) {
                    'gmail' => 'Arrived in Gmail',
                    'email' => 'Arrived in your Expend mailbox',
                    'telegram' => 'Sent from Telegram',
                    'drive' => 'From a calendar entry’s files',
                    default => 'Added',
                }.($name ? ': '.$name : ''),
                'detail' => DocumentArrival::words($a->reason),
                'by' => match ($a->channel) {
                    'gmail' => 'found in Gmail by Expend',
                    'upload', 'telegram' => 'added by you',
                    default => 'found by Expend',
                },
                'state' => 'linked',
                'open' => ['href' => '/documents/'.$a->document_id],
            ]);
        }

        return $out;
    }

    /**
     * Replies about the job's invoices and remittances for them (stage M's mail_events.received_at). Their to-do item
     * holds what to do; here they only show.
     *
     * @param  Collection<int, Invoice>  $invoices
     */
    private static function mail(Collection $invoices): array
    {
        if ($invoices->isEmpty()) {
            return [];
        }
        $out = [];
        foreach (MailEvent::query()->whereIn('invoice_id', $invoices->pluck('id')->all())->with(['client:id,name', 'invoice:id,number,bill_to_name'])->orderBy('id')->get() as $e) {
            $at = self::local($e->received_at ?? $e->created_at);
            $number = $e->invoice?->number ?: 'the invoice';
            $out[] = self::row('mail:'.$e->id, 'mail', $at?->format('Y-m-d') ?? '1970-01-01', [
                'time' => $at?->format('H:i'),
                'title' => $e->kind === 'reply' ? MailEvents::who($e).' replied about '.$number : 'Remittance from '.MailEvents::who($e, 'a client'),
                'detail' => self::join([$e->kind === 'remittance' ? 'For '.$number : null, $e->resolved_at ? 'Dealt with' : null]),
                'amount_minor' => $e->amount_minor, 'currency' => $e->amount_minor !== null ? ($e->currency ?: 'GBP') : null,
                'by' => 'found in Gmail by Expend',
                'state' => 'linked',
                'open' => ['href' => '/invoices/'.$e->invoice_id],
            ]);
        }

        return $out;
    }

    /** The PO requests Expend put in your Gmail drafts for the job, and when you sent them (stage M's po_requests). */
    private static function poRequests(WorkJob $job): array
    {
        $out = [];
        foreach (PoRequest::query()->where('work_job_id', $job->id)->orderBy('id')->get() as $r) {
            foreach (['drafted' => $r->drafted_at, 'sent' => $r->sent_at] as $what => $when) {
                $at = self::local($when);
                if ($at === null) {
                    continue;
                }
                $out[] = self::row('po_request:'.$r->id.':'.$what, 'po_request', $at->format('Y-m-d'), [
                    'time' => $at->format('H:i'),
                    'title' => $what === 'sent' ? 'PO request sent' : 'PO request put in your Gmail drafts',
                    'detail' => $r->subject ?: null,
                    'by' => $what === 'sent' ? 'sent by you' : 'made by Expend when you pressed',
                    'state' => 'linked',
                    'open' => ['tab' => 'details', 'anchor' => 'po'],
                ]);
            }
        }

        return $out;
    }

    /**
     * What's expected but missing, each by the rule the to-do list uses, so the two agree. Snoozed or "not relevant"
     * ones are grey with no buttons.
     *
     * @param  Collection<int, Invoice>  $invoices
     */
    private static function missing(WorkJob $job, Collection $invoices): array
    {
        $out = [];

        // No PO: the to-do list's no_po:{job} (TodoList::withoutPo).
        if (TodoList::withoutPo(collect([$job]))->isNotEmpty()) {
            $started = $job->starts_on->lte(today());
            $out[] = self::missingRow('no_po:'.$job->id, $job->starts_on->format('Y-m-d'), 'No PO yet',
                'Job '.($started ? 'started ' : 'starts ').$job->starts_on->format('j M Y').'. Link the PO email or file, add the number, or mark it not needed.',
                [self::todo('job_no_po', $job->id, 'No PO needed'), ['kind' => 'open', 'label' => 'Ask for it', 'tab' => 'details', 'anchor' => 'po']]);
        }

        // The job's own item on the to-do list, by its very rules (TodoList's "Is it done?", "Invoice <job>", or "hasn't
        // paid yet" for a client who pays without an invoice), so the two always agree: jobItem().
        if (($item = self::jobItem($job)) !== null) {
            $out[] = $item;
        }

        // Not paid by the due date: each sent invoice overdue (ChaseLadder::overdue) with something still to come, as
        // the to-do list's invoice_overdue:{invoice}, in its words for each case: money you paid back against it, money
        // that came in another currency, part-paid, unpaid, and a payment that may be for it waiting in the Inbox. The
        // reminder stays on the invoice's page (ChaseLadder::make gets no caller here).
        $issued = $invoices->where('status', 'issued')->filter(fn (Invoice $i) => $i->sent_at !== null && $i->due_date !== null && $i->due_date->lt(today()))->values();
        $received = $issued->isEmpty() ? [] : InvoicePayments::received($issued);
        foreach ($issued as $i) {
            $late = ChaseLadder::overdue($i, today());
            $r = $received[$i->id] ?? InvoicePayments::EMPTY;
            if ($late === null || $r['outstanding'] <= 0) {
                continue;
            }
            [$title, $detail, $unpaid] = self::overdueWords($i, $late, $r);
            $inbox = $unpaid && $r['waiting'] > 0;
            $out[] = self::missingRow('invoice_overdue:'.$i->id, CarbonImmutable::parse($late['from'])->format('Y-m-d'), $title, $detail,
                [$inbox ? ['kind' => 'open', 'label' => 'Open the Inbox', 'href' => '/inbox'] : ['kind' => 'open', 'label' => 'Open the invoice', 'href' => '/invoices/'.$i->id]],
                'amber', ['amount_minor' => (int) $r['outstanding'], 'currency' => $i->currency ?: 'GBP']);
        }

        // Short of the PO, and costs not charged: the to-do list's closeout:{job} (JobCloseout, the call
        // TodoList::dismissKeyFor makes). One you hid is grey, by the keys the list hides it by.
        try {
            foreach ((new JobCloseout([$job->id]))->detect(new CycleContext) as $d) {
                $out[] = self::missingRow([$d->key, ...$d->hiddenUnder], $job->ends_on->format('Y-m-d'), $d->title, $d->detail,
                    $d->href ? [['kind' => 'open', 'label' => 'Open', 'href' => $d->href]] : [], 'amber',
                    ['amount_minor' => $d->amountPence, 'currency' => $d->currency]);
            }
        } catch (Throwable $e) {
            report($e);
            $out[] = self::row('missing:closeout', 'missing', $job->ends_on->format('Y-m-d'), ['title' => 'Couldn’t check what’s short of the PO just now.',
                'state' => 'missing', 'level' => 'grey']);
        }

        // A stay or journey you paid, linked to the job, with no bank line a week after it ended. Not when the client
        // booked or paid it.
        $stays = TravelItem::query()->where('work_job_id', $job->id)->where('status', '!=', 'cancelled')->whereIn('decision', self::PAID_DECISIONS)
            ->where('amount_minor', '>', 0)->whereNull('bank_transaction_id')->where(fn ($q) => $q->whereNull('payment')->orWhere('payment', '!=', 'paid_by_other'))
            ->orderBy('starts_on')->get();
        foreach ($stays as $t) {
            $end = $t->ends_on ?? $t->starts_on;
            if (CarbonImmutable::parse($end->format('Y-m-d'))->gte(CarbonImmutable::parse(today()->format('Y-m-d'))->subDays(self::NO_BANK_DAYS))) {
                continue;
            }
            $dates = $t->ends_on && ! $t->ends_on->isSameDay($t->starts_on)
                ? ($t->starts_on->isSameMonth($t->ends_on) ? $t->starts_on->format('j').'–'.$t->ends_on->format('j M') : $t->starts_on->format('j M').' – '.$t->ends_on->format('j M'))
                : $t->starts_on->format('j M');
            $out[] = self::missingRow('stay_no_bank:'.$t->id, $end->format('Y-m-d'),
                ($t->kind === 'hotel' ? 'Stay' : (TravelItem::KINDS[$t->kind] ?? 'Journey')).' paid, but no bank line found: '.$t->provider.', '.$dates,
                'Link its payment in Stays & travel, or say how it was paid.', [['kind' => 'open', 'label' => 'Open', 'href' => '/travel?year='.UkTaxYear::fromDate($t->starts_on)->label()]],
                'amber', ['amount_minor' => $t->amount_minor, 'currency' => $t->currency ?: 'GBP'], false);
        }

        return $out;
    }

    /**
     * The job's own to-do item, worked out as TodoList::jobItems works it out for a finished job (the same rules, in
     * the same order, from the same pieces: JobStage::finishAt and isDue, JobBilling::billed and short, the job's latest
     * draft, its paying client's invoice route), or null when the to-do list has none for it:
     *  - "Is it done?" (job_done:{id}) while it's booked and finished in the last 60 days: answered on the Details tab,
     *    where it's asked (Done, Not yet, Cancelled…);
     *  - none when it isn't finished yet, is billed already, or you said "Not yet" lately;
     *  - its draft to check, or its invoice to make (invoice:{id}), grey from the finish and amber 14 days after;
     *  - for a client who pays without an invoice from you (invoice route none), nothing until 45 days after its last
     *    day (TodoList::NO_INVOICE_DAYS), then "hasn't paid for it yet".
     */
    private static function jobItem(WorkJob $job): ?array
    {
        // Only a finished job (the to-do list's own query): its last day today or before, not cancelled unless a fee or
        // costs are owed.
        if ($job->ends_on->format('Y-m-d') > today()->format('Y-m-d') || ($job->status === 'cancelled' && ! in_array($job->cancel_charge, ['fee', 'costs'], true))) {
            return null;
        }
        $now = CarbonImmutable::now();
        $hidden = TodoDismissal::activeKeys();
        $billed = JobBilling::billed([(int) $job->id]);
        $short = $billed === [] ? [] : JobBilling::short(collect([$job]), $billed);
        $finish = JobStage::finishAt($job);
        $paidUp = isset($billed[$job->id]) && ! isset($short[$job->id]);
        $finished = $finish->setTimezone(self::TZ);
        $days = (int) CarbonImmutable::parse($finished->format('Y-m-d'))->diffInDays(CarbonImmutable::parse(today()->format('Y-m-d')), false);
        $level = $days >= self::AMBER_DAYS ? 'amber' : 'grey';

        if (JobStage::isDue($job, $finish, $now, $paidUp, $hidden)) {
            return self::missingRow('job_done:'.$job->id, $finished->format('Y-m-d'), 'Is it done?',
                'Last day was '.$job->ends_on->format('D j M Y').'. Marking it done gets its invoice ready to check.',
                [['kind' => 'open', 'label' => 'Answer it', 'tab' => 'details', 'anchor' => 'done']], $level);
        }
        if (($job->status === 'booked' && $finish->gt($now)) || $paidUp
            || ($job->status === 'booked' && isset($hidden['job_done:'.$job->id]) && $finish->gt($now->subDays(JobStage::DONE_WINDOW_DAYS)))) {
            return null; // not finished yet, billed already, or you said it isn't finished (or not to ask) lately
        }
        $part = isset($short[$job->id]) ? ' '.IncomeText::money($short[$job->id]['paid']).' of '.IncomeText::money($short[$job->id]['expected']).' has come in.' : '';
        $cancelled = $job->status === 'cancelled'
            ? ' Cancelled: '.($job->cancel_charge === 'fee' ? 'a '.IncomeText::money((int) $job->cancel_fee_pence).' cancellation fee is owed.' : 'your costs are owed.') : '';
        $when = 'Finished '.$finished->format('j M Y').'.';
        $title = $level === 'amber' ? 'Not invoiced: finished '.$days.' '.($days === 1 ? 'day' : 'days').' ago' : 'Not invoiced yet';

        $draft = Invoice::query()->where('status', 'draft')->where('work_job_id', $job->id)->orderByDesc('id')->value('id');
        if ($draft !== null) {
            return self::missingRow('invoice:'.$job->id, $finished->format('Y-m-d'), $title, $when.$part.$cancelled.' Its draft is ready to check.',
                [['kind' => 'open', 'label' => 'Open the draft', 'href' => '/invoices/'.$draft]], $level);
        }
        // Its paying client (one merged into another is that one).
        $client = $job->client?->merged_into_id !== null ? Client::query()->find(ClientIds::resolve((int) $job->client_id)) : $job->client;
        if ($client?->invoiceRoute() === 'none' && $job->status !== 'cancelled') {
            // They pay without an invoice from you: only once they're late.
            return $job->ends_on->lt(today()->subDays(TodoList::NO_INVOICE_DAYS))
                ? self::missingRow('invoice:'.$job->id, $finished->format('Y-m-d'), $client->name.' hasn’t paid for it yet',
                    'They pay without an invoice from you. '.$when.$part, [self::todo('job_invoice', $job->id, 'Make the invoice')])
                : null;
        }

        return self::missingRow('invoice:'.$job->id, $finished->format('Y-m-d'), $title, $when.$part.$cancelled, [self::todo('job_invoice', $job->id, 'Make the invoice')], $level);
    }

    /**
     * An overdue invoice's title and detail in the to-do list's own words for invoice_overdue: (TodoList::workOut's case
     * split, with ChaseLadder::paidBack's sentence), less what's about its reminder in Gmail and the late-payment
     * charges, which the invoice's page has. And whether it's the plain unpaid case, whose to-do item opens the Inbox
     * while a payment that may be for it waits there.
     *
     * @param  array{from: string, days: int}  $late  ChaseLadder::overdue()
     * @param  array<string, mixed>  $r  InvoicePayments::received()'s row
     * @return array{0: string, 1: string, 2: bool}
     */
    private static function overdueWords(Invoice $i, array $late, array $r): array
    {
        $currency = $i->currency ?: 'GBP';
        $money = fn (int $minor) => Money::format($minor, $currency);
        $dueOn = CarbonImmutable::parse($late['from']);
        $ago = (int) $late['days'];
        $days = $ago.' '.($ago === 1 ? 'day' : 'days');
        // The date printed on the invoice; one sent late is overdue only from its terms after it went.
        $printed = $i->due_date !== null ? CarbonImmutable::parse($i->due_date->format('Y-m-d')) : $dueOn;
        $due = $printed->isSameDay($dueOn) ? 'due '.$dueOn->format('j M Y').' ('.$days.' ago)'
            : 'due '.$printed->format('j M Y').', sent late so overdue since '.$dueOn->format('j M Y').' ('.$days.')';
        $client = $i->bill_to_name ?: 'the client';
        $inbox = $r['waiting'] > 0 ? ' '.Money::format((int) $r['waiting']).' that may be for it is waiting in the Inbox: decide it first.' : '';

        return match (true) {
            $r['refunded'] > 0 => ["Invoice {$i->number}: you paid money back",
                $money((int) $i->total_minor).' from '.$client.', '.$due.'. '.ucfirst(ChaseLadder::paidBack($i, (int) $r['refunded'], $currency)).$inbox, false],
            $r['elsewhere'] > 0 => ["Invoice {$i->number}: check it’s been paid",
                $money((int) $i->total_minor).' from '.$client.', '.$due.'. '.Money::format((int) $r['elsewhere']).' came in for this job in another currency, so Expend can’t tell how much of the invoice it covers.'.$inbox, false],
            $r['paid'] > 0 => ["Invoice {$i->number} part-paid",
                $money((int) $r['paid']).' of '.$money((int) $i->total_minor).' received from '.$client.', '.$due.'; '.$money((int) $r['outstanding']).' still to come.'.$inbox, false],
            default => ["Invoice {$i->number} unpaid", $money((int) $i->total_minor).' from '.$client.', '.$due.'.'.$inbox, true],
        };
    }

    /**
     * One "expected but missing" row. Hidden on the to-do list under any of its keys (a snooze, or "not relevant"), it's
     * grey with when it comes back, and no buttons.
     *
     * @param  string|list<string>  $keys  the to-do keys it's hidden by (the first is its own)
     * @param  list<array<string, mixed>>  $actions
     */
    private static function missingRow(string|array $keys, string $date, string $title, ?string $detail, array $actions, string $level = 'amber', array $extra = [], bool $todo = true): array
    {
        $keys = (array) $keys;
        $hidden = $todo ? TodoDismissal::query()->whereIn('key', array_values(array_unique($keys)))->where(fn ($q) => $q->whereNull('until')->orWhere('until', '>', now()))
            ->orderByRaw('until IS NULL DESC')->first() : null;

        return self::row('missing:'.$keys[0], 'missing', $date, $extra + [
            'title' => $title, 'detail' => $detail,
            'by' => $hidden === null ? null : ($hidden->until === null ? 'You said not relevant' : 'Snoozed until '.$hidden->until->copy()->setTimezone(self::TZ)->format('D j M')),
            'state' => $hidden === null ? 'missing' : 'snoozed',
            'level' => $hidden === null ? $level : 'grey',
            'actions' => $hidden === null ? $actions : [],
        ]);
    }

    /** A to-do press, with the fingerprint of what it would act on now (Fingerprints::attach). */
    private static function todo(string $code, int|string $id, string $label): array
    {
        $a = Fingerprints::attach([['code' => $code, 'id' => (string) $id, 'label' => $label]])[0];

        return ['kind' => 'todo', 'label' => $label, 'code' => $code, 'id' => (string) $id, 'fp' => $a['fp']];
    }

    /** @param  array<string, mixed>  $over */
    private static function row(string $key, string $kind, string $date, array $over = []): array
    {
        return $over + ['key' => $key, 'kind' => $kind, 'sub' => null, 'date' => $date, 'time' => null, 'title' => '', 'detail' => null, 'amount_minor' => null,
            'currency' => null, 'signed' => false, 'by' => null, 'state' => null, 'open' => null, 'why' => null, 'actions' => []];
    }

    private static function local(?CarbonInterface $at): ?CarbonImmutable
    {
        return $at === null ? null : CarbonImmutable::instance($at)->setTimezone(self::TZ);
    }

    /** @param  list<?string>  $parts */
    private static function join(array $parts): ?string
    {
        $parts = array_values(array_filter($parts, fn ($p) => $p !== null && trim((string) $p) !== ''));

        return $parts === [] ? null : implode(' · ', $parts);
    }
}
