<?php

namespace App\Domain\Calendar;

use App\Domain\Clients\ClientIds;
use App\Domain\Invoices\InvoicePayments;
use App\Domain\Jobs\JobStage;
use App\Domain\Tax\FilingDates;
use App\Domain\Tax\TaxPot;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\Opportunity;
use App\Models\TaxYear;
use App\Models\WorkJob;
use App\Support\UkTaxYear;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * What Expend's own "Expend" calendar in Google should hold (Stage C6), worked out from Expend's records: your jobs
 * coloured by where they are, holds pencilled in, "Bill: <job>" from the day after a job until it's invoiced, invoice
 * due dates and tax dates. Every event is all day, marked free (it never makes you look busy), with no reminders (you
 * asked for reminders only when you ask) and no guests.
 *
 * No amounts, anywhere (your choice): titles and descriptions carry names, dates, invoice numbers and where a job is,
 * never money, and clean() takes out anything that looks like an amount from the names you typed.
 *
 * Read only: nothing here writes. OwnCalendarWriter compares this with what was written and sends the difference.
 */
final class OwnCalendarPlan
{
    public const TZ = 'Europe/London';

    /** Holds, due dates and tax dates: from this many days back. */
    public const BACK_DAYS = 60;

    /** Everything: up to this many days ahead. */
    public const AHEAD_DAYS = 400;

    /** Jobs and their bills: from this many days back (a job stays on the calendar while it's invoiced and paid). */
    public const JOB_BACK_DAYS = 400;

    /** Google's event colours (colorId of its event palette). */
    public const COLOURS = ['hold' => '5', 'confirmed' => '9', 'invoiced' => '6', 'paid' => '10', 'bill' => '11', 'billed' => '8', 'due' => '4', 'tax' => '3'];

    /** JobStage stages that mean an issued invoice is waiting for its money, and those that mean it's settled. */
    private const INVOICED = ['not_sent', 'sent', 'overdue', 'part_paid'];

    private const PAID = ['paid', 'closed'];

    /** The stages of a finished job with nothing issued yet that should be billed. */
    private const TO_BILL = ['done_due', 'not_done', 'draft', 'done_no_draft', 'cancelled_to_invoice'];

    /**
     * Every event Expend's calendar should hold, by ref (job:{id}:{first date}, hold:{opportunity}, bill:{job},
     * due:{invoice}, tax:{year}:{return|balance|poa2}).
     *
     * @return array<string, array{title:string, description:string, first:string, last:string, colour:string, link:string}>
     */
    public function desired(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $today = $now->setTimezone(self::TZ)->startOfDay();
        $out = [];
        $this->jobs($now, $today, $out);
        $this->holds($today, $out);
        $this->dues($today, $out);
        $this->tax($now, $today, $out);

        return $out;
    }

    /** The fixed event id: 40 hex characters, which are inside Google's base32hex (a-v, 0-9). A new calendar gives new ids. */
    public static function eventId(string $calendarId, string $ref): string
    {
        return sha1('expend|'.$calendarId.'|'.$ref);
    }

    /**
     * The event as Google takes it: all day (Google's end date is the day after the last), free, no reminders, no
     * guests, Expend's mark (expend=1) and its ref in the hidden private properties, and "Open in Expend" at the end.
     */
    public static function payload(string $calendarId, string $ref, array $item): array
    {
        return [
            'id' => self::eventId($calendarId, $ref),
            'summary' => $item['title'],
            'description' => trim($item['description']."\n\nOpen in Expend: ".$item['link']),
            'start' => ['date' => $item['first']],
            'end' => ['date' => CarbonImmutable::parse($item['last'])->addDay()->format('Y-m-d')],
            'transparency' => 'transparent',
            'colorId' => $item['colour'],
            'reminders' => ['useDefault' => false, 'overrides' => []],
            'extendedProperties' => ['private' => ['expend' => '1', 'expend_ref' => $ref]],
            'status' => 'confirmed',
        ];
    }

    /** A hash of what's sent for an event: the same payload is never sent twice. */
    public static function sha(array $payload): string
    {
        return sha1(json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    /**
     * The parts of an event Expend sets, as Google gives them back, to see whether an event in Google still says what
     * Expend wrote (the daily check rewrites any that don't).
     */
    public static function shape(array $event): array
    {
        return [
            'summary' => (string) ($event['summary'] ?? ''),
            'description' => (string) ($event['description'] ?? ''),
            'start' => (string) data_get($event, 'start.date', ''),
            'end' => (string) data_get($event, 'end.date', ''),
            'transparency' => (string) ($event['transparency'] ?? 'opaque'),
            'colour' => (string) ($event['colorId'] ?? ''),
            'reminders' => (bool) data_get($event, 'reminders.useDefault', true) || data_get($event, 'reminders.overrides', []) !== [],
            'ref' => (string) data_get($event, 'extendedProperties.private.expend_ref', ''),
        ];
    }

    /** Currency codes taken out with the number next to them (GBP450, 450 EUR, CHF 450). */
    private const CODES = 'GBP|EUR|USD|CHF|AUD|CAD|NZD|JPY|CNY|HKD|SGD|AED|SEK|NOK|DKK|PLN|CZK|HUF|ZAR|INR';

    /**
     * Words without amounts: any currency sign with the number before or after it, a currency code with its number
     * (written together or apart), "pounds"/"quid", a number with pence, a rate (450/day, 450 per day, 450 a day,
     * 450 day rate, 30/hr) and thousands written with k (1.2k, 15k; a lone "4K" is a screen, kept). Any sign left over
     * goes too. A job you called "Acme £500 day" goes on the calendar as "Acme day" (the owner's choice: no amounts).
     */
    public static function clean(?string $text): string
    {
        $text = (string) $text;
        $number = '\d[\d,]*(?:\.\d+)?';
        $rate = '(?:\s?\/\s?(?:day|d|hr|hour|h|wk|week|night|show)\b|\s?(?:per|a|an)\s+(?:day|hour|hr|week|night|show)\b|\s?(?:day|daily|hourly)?\s?rate\b)';
        $patterns = [
            '/\p{Sc}\s?'.$number.'\s?(?:k\b|m\b|p\b)?'.$rate.'?/iu',              // £450, ¥45000, $300/day
            '/'.$number.'\s?\p{Sc}'.$rate.'?/iu',                                       // 450€
            '/\b(?:'.self::CODES.')\s?'.$number.'\s?(?:k\b|m\b)?'.$rate.'?/iu',       // GBP450, CHF 450
            '/\b'.$number.'\s?(?:k\s?)?(?:'.self::CODES.'|pounds?|quid|euros?|dollars?)\b'.$rate.'?/iu', // 450 GBP, 2k pounds
            '/\b'.$number.$rate.'/iu',                                                    // 450/day, 450 day rate, 450 a day
            '/\b(?:\d+[.,]\d+|\d{2,})\s?k\b/iu',                                    // 1.2k, 15k
            '/\d+\.\d{2}\b/u',                                                         // 450.00
        ];
        foreach ($patterns as $pattern) {
            $text = preg_replace($pattern, '', $text) ?? $text;
        }
        $text = preg_replace('/\p{Sc}/u', '', $text) ?? $text;

        return trim(preg_replace('/\s{2,}/u', ' ', $text) ?? $text, " \t\n\r\0\x0B-·,:@/");
    }

    /**
     * Each job not cancelled, as one event per run of back-to-back days, coloured by where it is: booked, invoiced or
     * paid. And its bill: "Bill: <job>" from the day after it finished to today, until an invoice is issued; then
     * "✓ Billed: <job>", ending on the day it was issued. A client who pays without an invoice, and a job cancelled
     * with nothing to bill, never get one. A bill only shows within JobStage::DONE_WINDOW_DAYS (60) of the job
     * finishing, as "Done?" and the to-do list's invoice nudges do: an older job left unbilled (often billed outside
     * Expend) doesn't become a bar months long, and one invoiced later than that gets no "✓ Billed" bar.
     */
    private function jobs(CarbonImmutable $now, CarbonImmutable $today, array &$out): void
    {
        $from = $today->subDays(self::JOB_BACK_DAYS);
        $to = $today->addDays(self::AHEAD_DAYS);
        $jobs = WorkJob::query()->with('days')
            ->whereDate('ends_on', '>=', $from->format('Y-m-d'))->whereDate('starts_on', '<=', $to->format('Y-m-d'))
            ->orderBy('starts_on')->orderBy('id')->get();
        if ($jobs->isEmpty()) {
            return;
        }
        $stages = JobStage::of($jobs, $now);
        $names = $this->clientNames($jobs->pluck('client_id')->all());
        $issued = Invoice::query()->whereIn('work_job_id', $jobs->pluck('id'))->whereIn('status', InvoicePayments::PAYABLE)
            ->orderBy('issue_date')->orderBy('id')->get(['id', 'work_job_id', 'issue_date', 'issued_at'])->groupBy('work_job_id');
        $fromDay = $from->format('Y-m-d');
        $toDay = $to->format('Y-m-d');

        foreach ($jobs as $job) {
            $stage = (string) ($stages[$job->id]['stage'] ?? '');
            $hasInvoice = ($stages[$job->id]['invoice_id'] ?? null) !== null;
            $title = self::clean($job->title) ?: 'Job';
            $client = $names[(int) $job->client_id] ?? null;
            $link = url('/jobs/'.$job->id);

            if ($job->status !== 'cancelled') {
                [$prefix, $word, $colour] = match (true) {
                    in_array($stage, self::PAID, true) => ['Paid: ', 'Paid', self::COLOURS['paid']],
                    in_array($stage, self::INVOICED, true) && $hasInvoice => ['Invoiced: ', 'Invoiced', self::COLOURS['invoiced']],
                    default => ['', 'Confirmed', self::COLOURS['confirmed']],
                };
                $description = implode(' · ', array_filter([$word, $client, self::clean($job->location) ?: null]));
                foreach (self::runs($job->workDates()) as [$first, $last]) {
                    if ($last < $fromDay || $first > $toDay) {
                        continue;
                    }
                    $out['job:'.$job->id.':'.$first] = ['title' => $prefix.$title, 'description' => $description, 'first' => $first, 'last' => $last,
                        'colour' => $colour, 'link' => $link];
                }
            }

            // The bill: only once the job has finished, and only for what's to be invoiced.
            $finish = JobStage::finishAt($job);
            if ($finish->gt($now) || ($job->status === 'cancelled' && ! in_array($job->cancel_charge, ['fee', 'costs'], true))) {
                continue;
            }
            $start = $finish->setTimezone(self::TZ)->startOfDay()->addDay();
            $invoice = ($issued[$job->id] ?? collect())->first();
            if ($invoice !== null) {
                $on = $invoice->issue_date ? CarbonImmutable::parse($invoice->issue_date->format('Y-m-d'), self::TZ)
                    : CarbonImmutable::instance($invoice->issued_at ?? $now)->setTimezone(self::TZ)->startOfDay();
                if ($on->lt($start) || $on->lt($from) || $on->gt($start->addDays(JobStage::DONE_WINDOW_DAYS))) {
                    continue; // invoiced by the day after it finished (never a bill waiting), or long after (no bar by then)
                }
                $out['bill:'.$job->id] = ['title' => '✓ Billed: '.$title, 'description' => 'Invoiced on '.$on->format('j M Y').'.',
                    'first' => $start->format('Y-m-d'), 'last' => $on->format('Y-m-d'), 'colour' => self::COLOURS['billed'], 'link' => $link];

                continue;
            }
            if (! in_array($stage, self::TO_BILL, true) || $start->gt($today) || $start->lt($today->subDays(JobStage::DONE_WINDOW_DAYS))) {
                continue; // not to bill yet, or finished too long ago for a bar (the job's own event stays)
            }
            $out['bill:'.$job->id] = ['title' => 'Bill: '.$title, 'description' => 'Not invoiced yet.',
                'first' => $start->format('Y-m-d'), 'last' => $today->format('Y-m-d'), 'colour' => self::COLOURS['bill'], 'link' => $link];
        }
    }

    /** Holds you haven't made a job of yet (on hold or offered), with dates: "Pencilled: …", first day to last. */
    private function holds(CarbonImmutable $today, array &$out): void
    {
        $from = $today->subDays(self::BACK_DAYS)->format('Y-m-d');
        $to = $today->addDays(self::AHEAD_DAYS)->format('Y-m-d');
        $holds = Opportunity::query()->whereIn('status', ['held', 'offered'])->whereNull('work_job_id')
            ->where(fn ($q) => $q->whereNotNull('starts_on')->orWhereNotNull('dates'))->orderBy('id')->get();
        foreach ($holds as $hold) {
            $days = $hold->dayDates();
            if ($days === []) {
                continue;
            }
            [$first, $last] = [$days[0], $days[count($days) - 1]];
            if ($last < $from || $first > $to) {
                continue;
            }
            $title = self::clean($hold->title) ?: (self::clean($hold->client_name) ?: 'a hold');
            $out['hold:'.$hold->id] = ['title' => 'Pencilled: '.$title, 'description' => 'A hold, not confirmed yet.', 'first' => $first, 'last' => $last,
                'colour' => self::COLOURS['hold'], 'link' => url('/opportunities/'.$hold->id)];
        }
    }

    /** Issued invoices' due dates: "Due: INV-0042 · Acme Events", or "✓ Paid: …" once paid. */
    private function dues(CarbonImmutable $today, array &$out): void
    {
        $invoices = Invoice::query()->whereIn('status', InvoicePayments::PAYABLE)->whereNotNull('due_date')
            ->whereDate('due_date', '>=', $today->subDays(self::BACK_DAYS)->format('Y-m-d'))
            ->whereDate('due_date', '<=', $today->addDays(self::AHEAD_DAYS)->format('Y-m-d'))
            ->with('job:id,client_id')->orderBy('due_date')->orderBy('id')->get();
        if ($invoices->isEmpty()) {
            return;
        }
        $received = InvoicePayments::received($invoices);
        $names = $this->clientNames($invoices->map(fn (Invoice $i) => $i->client_id ?? $i->job?->client_id)->all());
        foreach ($invoices as $invoice) {
            $number = self::clean((string) $invoice->number) ?: 'an invoice';
            $client = $names[(int) ($invoice->client_id ?? $invoice->job?->client_id)] ?? null;
            $paid = ($received[$invoice->id]['state'] ?? null) === 'paid';
            $day = $invoice->due_date->format('Y-m-d');
            $out['due:'.$invoice->id] = ['title' => ($paid ? '✓ Paid: ' : 'Due: ').$number.($client ? ' · '.$client : ''),
                'description' => 'Invoice '.$number.($client ? ' to '.$client : '').'.', 'first' => $day, 'last' => $day,
                'colour' => self::COLOURS['due'], 'link' => url('/invoices/'.$invoice->id)];
        }
    }

    /**
     * Tax dates: each return not filed yet (by its filing date), the 31 January payment after each year, and the
     * second payment on account on 31 July when the tax pot shows one.
     */
    private function tax(CarbonImmutable $now, CarbonImmutable $today, array &$out): void
    {
        $from = $today->subDays(self::BACK_DAYS);
        $to = $today->addDays(self::AHEAD_DAYS);
        $in = fn (?CarbonImmutable $d) => $d !== null && $d->gte($from) && $d->lte($to);
        $current = UkTaxYear::fromDate($today->format('Y-m-d'));
        $records = TaxYear::query()->get()->keyBy('label');
        $labels = collect([...$records->keys()->all(), $current->previous()->label(), $current->label()])->unique()->sort()->values();
        $item = fn (string $title, CarbonImmutable $on, string $label) => ['title' => $title, 'description' => 'From your tax years in Expend.',
            'first' => $on->format('Y-m-d'), 'last' => $on->format('Y-m-d'), 'colour' => self::COLOURS['tax'], 'link' => url('/years/'.$label)];

        foreach ($labels as $label) {
            try {
                $year = UkTaxYear::fromLabel((string) $label);
            } catch (Throwable) {
                continue;
            }
            $record = $records[$year->label()] ?? null;
            $filed = $record !== null && ($record->filed_on !== null || in_array($record->status, ['filed', 'amending'], true));
            if (! $filed) {
                try {
                    $deadline = FilingDates::deadline($year->label(), $record);
                } catch (Throwable $e) {
                    report($e);
                    $deadline = null;
                }
                $deadline = $deadline ? CarbonImmutable::parse($deadline->format('Y-m-d'), self::TZ) : null;
                if ($in($deadline)) {
                    $out['tax:'.$year->label().':return'] = $item('Tax return '.$year->label().' due', $deadline, $year->label());
                }
            }
            $balance = CarbonImmutable::create($year->startYear + 2, 1, 31, 0, 0, 0, self::TZ);
            if ($in($balance)) {
                $out['tax:'.$year->label().':balance'] = $item('Tax payment due ('.$year->label().' balance)', $balance, $year->label());
            }
        }

        $july = $this->julyPayment($now);
        if ($july !== null) {
            $on = CarbonImmutable::parse($july['due_on'], self::TZ);
            if ($in($on)) {
                $out['tax:'.$july['year'].':poa2'] = $item('Second payment on account due ('.$july['year'].')', $on, $july['year']);
            }
        }
    }

    /**
     * The second payment on account the tax pot expects on 31 July (its year and date only, never the sum), worked
     * out at most once an hour: it reads a year of your records.
     *
     * @return array{due_on:string, year:string}|null
     */
    private function julyPayment(CarbonImmutable $now): ?array
    {
        $key = 'own-calendar:july:'.$now->setTimezone(self::TZ)->format('Y-m-d-H');
        try {
            return Cache::remember($key, 3600, function () use ($now) {
                $need = app(TaxPot::class)->need($now->setTimezone(self::TZ));
                $july = $need['july'] ?? null;

                return is_array($july) ? ['due_on' => (string) $july['due_on'], 'year' => (string) $need['year']] : null;
            });
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    /** @return array<int, string> client id => its name (a merged client's: the one it was merged into), amounts taken out */
    private function clientNames(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map(fn ($id) => $id === null ? null : (int) $id, $ids))));
        if ($ids === []) {
            return [];
        }
        $resolved = ClientIds::resolveMany($ids);
        $names = Client::query()->whereKey(array_values(array_unique([...array_values($resolved), ...$ids])))->pluck('name', 'id');
        $out = [];
        foreach ($ids as $id) {
            $name = self::clean((string) ($names[$resolved[$id] ?? $id] ?? $names[$id] ?? ''));
            if ($name !== '') {
                $out[$id] = $name;
            }
        }

        return $out;
    }

    /**
     * Back-to-back days as runs, first to last.
     *
     * @param  list<string>  $dates  Y-m-d
     * @return list<array{0:string, 1:string}>
     */
    private static function runs(array $dates): array
    {
        $dates = array_values(array_unique($dates));
        sort($dates);
        $runs = [];
        foreach ($dates as $date) {
            $i = count($runs) - 1;
            if ($i >= 0 && CarbonImmutable::parse($runs[$i][1])->addDay()->format('Y-m-d') === $date) {
                $runs[$i][1] = $date;
            } else {
                $runs[] = [$date, $date];
            }
        }

        return $runs;
    }
}
