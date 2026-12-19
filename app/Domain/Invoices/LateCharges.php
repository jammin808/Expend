<?php

namespace App\Domain\Invoices;

use App\Domain\Audit\AuditLog;
use App\Domain\Income\IncomeClient;
use App\Domain\Intel\AuditContext;
use App\Domain\Tax\LatePaymentInterest;
use App\Domain\Todo\ChangedSince;
use App\Domain\Todo\Fingerprints;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\InvoiceEmail;
use App\Models\InvoiceLateClaim;
use App\Support\Money;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Late-payment charges you could claim on an overdue invoice to a business (Late Payment of Commercial Debts (Interest)
 * Act 1998), shown on the invoice and added to a reminder only when you tick them for it (owner's answer: "Show it, add
 * only if I tick"). Nothing is sent and no draft is touched by a tick: the next reminder you make carries one paragraph
 * with the figures, frozen on that reminder's row (invoice_emails.late_*).
 *
 * All in integer pence:
 *  - only for an issued invoice that was sent, is overdue and has money still to come, in pounds, whose client (its own,
 *    else its job's, a merged one as the client it went into) is a business whose terms don't set their own interest;
 *  - interest runs from the day after the later of the due date and the day it was sent plus its terms
 *    (ChaseLadder::overdue()'s "from"), up to and including today (London), at 8% over Bank Rate on the reference date
 *    (BankRate), fixed for the debt; simple, each run balance × rate × days ÷ 365 rounded down, a payment lowering the
 *    balance from the next day;
 *  - the fixed sum goes by the debt when interest started: £40 below £1,000, £70 below £10,000, else £100, once;
 *  - a rate not confirmed yet is shown as "about" and can't go in a reminder;
 *  - none are worked out while money was paid back against it (chasing it would ask for money that isn't owed) or a
 *    payment that may be for it waits in the Inbox (decided first, then they're worked out again).
 */
final class LateCharges
{
    public const TZ = 'Europe/London';

    public const ACT = 'Late Payment of Commercial Debts (Interest) Act 1998';

    /** Fingerprints' code for the tick (web only: never a Telegram button). */
    public const CODE = 'inv_late_claim';

    /**
     * The card for an invoice, or null when none applies (not issued, not sent, not overdue, paid or closed).
     *
     * @return array<string, mixed>|null state no_client | ask_type | own_terms | person | not_gbp | paid_back | waiting |
     *                                   no_dates | no_rate | provisional | ready, with the figures for provisional and ready
     */
    public static function for(Invoice $invoice, ?CarbonInterface $today = null): ?array
    {
        $today = self::day($today);
        if ($invoice->status !== 'issued' || $invoice->sent_at === null) {
            return null;
        }
        $overdue = ChaseLadder::overdue($invoice, $today);
        if ($overdue === null || $overdue['days'] < 1) {
            return null;
        }
        $r = InvoicePayments::received([$invoice])[$invoice->id] ?? InvoicePayments::EMPTY;
        if (! in_array($r['state'], ['unpaid', 'part_paid'], true) || $r['outstanding'] <= 0) {
            return null;
        }
        // The tick and the day it was made (London), so a tick kept while the card was hidden comes back with its date.
        $tickedAt = $invoice->exists ? InvoiceLateClaim::query()->on()->where('invoice_id', $invoice->id)->value('ticked_at') : null;
        $base = ['on' => $tickedAt !== null, 'ticked_on' => $tickedAt === null ? null : CarbonImmutable::parse($tickedAt, 'UTC')->setTimezone(self::TZ)->format('Y-m-d'),
            'days' => (int) $overdue['days'], 'client' => null];
        if (InvoicePayments::currencyOf($invoice) !== 'GBP') {
            return ['state' => 'not_gbp'] + $base;
        }
        $clientId = IncomeClient::ofInvoice($invoice);
        $client = $clientId === null ? null : Client::query()->find($clientId);
        if ($client === null) {
            return ['state' => 'no_client'] + $base;
        }
        $base['client'] = ['id' => (int) $client->id, 'name' => (string) $client->name, 'client_type' => $client->client_type,
            'own_interest_terms' => $client->own_interest_terms === null ? null : (bool) $client->own_interest_terms];
        if ($client->own_interest_terms === true) {
            return ['state' => 'own_terms'] + $base;
        }
        if ($client->client_type === 'individual') {
            return ['state' => 'person'] + $base;
        }
        if ($client->client_type !== 'business') {
            return ['state' => 'ask_type'] + $base;
        }

        // The payments, dated: when they don't add up to what came in (money in another currency, or income shared
        // with another invoice of the job), Expend can't tell when they came in.
        $dated = InvoicePayments::dated($invoice);
        // Money paid back against it (or out of its job's income): chasing it would ask for money that isn't owed
        // (as the to-do list and ChaseLadder::hold say), and the debt when interest started can't be told.
        $paidBack = max((int) $r['refunded'], -array_sum(array_map(fn (array $p) => min(0, $p['amount']), $dated)));
        if ($paidBack > 0) {
            return ['state' => 'paid_back', 'refunded_minor' => $paidBack] + $base;
        }
        // A payment that may be for it is waiting in the Inbox: decided first, then the charges are worked out again.
        if ((int) $r['waiting'] > 0) {
            return ['state' => 'waiting', 'waiting_minor' => (int) $r['waiting']] + $base;
        }
        if (array_sum(array_column($dated, 'amount')) !== (int) $r['paid']) {
            return ['state' => 'no_dates'] + $base;
        }
        $relevant = CarbonImmutable::parse($overdue['from']);
        $start = $relevant->addDay();
        $ref = BankRate::referenceDate($start);
        $rate = BankRate::on($ref);
        $base += ['from' => $start->format('Y-m-d'), 'to' => $today->format('Y-m-d'), 'due_on' => $relevant->format('Y-m-d'), 'ref_date' => $ref->format('Y-m-d')];
        if (in_array($ref->format('Y-m-d'), BankRate::mismatched(), true)) {
            return ['state' => 'no_rate', 'held' => true] + $base;
        }
        if ($rate === null) {
            return ['state' => 'no_rate', 'held' => false] + $base;
        }

        $rules = BankRate::rules();
        $pct = (string) BigDecimal::of($rate['pct'])->plus((string) ($rules['uplift_pct'] ?? '8'))->toScale(2);
        $owed = (int) $r['outstanding'];
        $paidTotal = array_sum(array_column($dated, 'amount'));
        $paidBefore = array_sum(array_map(fn (array $p) => $p['date']->lte($relevant) ? $p['amount'] : 0, $dated));
        $debt = $owed + $paidTotal - $paidBefore;
        if ($debt <= 0) {
            // Never a claim on nothing owed when interest started (it can't be, with nothing paid back: a guard).
            return ['state' => 'no_dates'] + $base;
        }
        $interest = LatePaymentInterest::calculate($owed + $paidTotal, $relevant, $today, $dated, [['from' => $start, 'pct' => $pct]], (int) ($rules['year_days'] ?? 365));
        $daily = BigDecimal::of($owed)->multipliedBy($pct)->dividedBy(100 * (int) ($rules['year_days'] ?? 365), 0, RoundingMode::DOWN)->toInt();
        $fixed = self::fixedSum($debt);

        return [
            'state' => $rate['confirmed'] ? 'ready' : 'provisional',
            'bank_rate' => $rate['pct'], 'rate' => $pct, 'checked_on' => $rate['checked_on'],
            'owed_minor' => $owed, 'debt_at_start_minor' => $debt, 'interest_minor' => (int) $interest['pence'], 'daily_minor' => $daily,
            'fixed_minor' => $fixed, 'total_minor' => (int) $interest['pence'] + $fixed,
            'segments' => array_map(fn (array $s) => array_intersect_key($s, array_flip(['from', 'to', 'days', 'balance_pence', 'pence'])), $interest['segments']),
        ] + $base;
    }

    /**
     * What a reminder made now carries: the figures, only while they're ticked for this invoice and ready (the rate
     * confirmed, nothing paid back, nothing waiting in the Inbox). Null otherwise (the reminder leaves them out).
     *
     * @return array{owed_minor:int, interest_minor:int, daily_minor:int, fixed_minor:int, rate:string, from:string, to:string}|null
     */
    public static function forReminder(Invoice $invoice, ?CarbonInterface $today = null): ?array
    {
        if (! self::ticked($invoice)) {
            return null;
        }
        $c = self::for($invoice, $today);
        if ($c === null || $c['state'] !== 'ready' || ! $c['on']) {
            return null;
        }

        return ['owed_minor' => $c['owed_minor'], 'interest_minor' => $c['interest_minor'], 'daily_minor' => $c['daily_minor'],
            'fixed_minor' => $c['fixed_minor'], 'rate' => $c['rate'], 'from' => $c['from'], 'to' => $c['to']];
    }

    /** Whether the charges are ticked for this invoice ("Add these to my next reminder"), ready or not. */
    public static function ticked(Invoice $invoice): bool
    {
        return $invoice->exists && InvoiceLateClaim::query()->on()->where('invoice_id', $invoice->id)->exists();
    }

    /**
     * The charges as written into a reminder, read back from its row, or null when it carried none.
     *
     * @return array{owed_minor:int, interest_minor:int, daily_minor:int, fixed_minor:int, rate:string, from:string, to:string}|null
     */
    public static function fromRow(?InvoiceEmail $row): ?array
    {
        if ($row === null || $row->late_rate === null || $row->late_rate === '') {
            return null;
        }

        return ['owed_minor' => (int) $row->late_owed_minor, 'interest_minor' => (int) $row->late_interest_minor, 'daily_minor' => (int) $row->late_daily_minor,
            'fixed_minor' => (int) $row->late_fixed_minor, 'rate' => (string) $row->late_rate,
            'from' => $row->late_from?->format('Y-m-d') ?? '', 'to' => $row->late_to?->format('Y-m-d') ?? ''];
    }

    /**
     * The columns a reminder's row keeps for these charges (all null when it carries none).
     *
     * @return array<string, mixed>
     */
    public static function columns(?array $late): array
    {
        return [
            'late_owed_minor' => $late['owed_minor'] ?? null, 'late_interest_minor' => $late['interest_minor'] ?? null,
            'late_daily_minor' => $late['daily_minor'] ?? null, 'late_fixed_minor' => $late['fixed_minor'] ?? null,
            'late_rate' => $late['rate'] ?? null, 'late_from' => $late['from'] ?? null, 'late_to' => $late['to'] ?? null,
        ];
    }

    /**
     * The reminder's paragraph (the same in the Gmail draft and Expend's own email), from the frozen figures only, so
     * the words are the same on any later day.
     */
    public static function paragraph(array $late, ?Invoice $invoice = null): string
    {
        $days = (int) CarbonImmutable::parse($late['from'])->diffInDays(CarbonImmutable::parse($late['to'])) + 1;
        $total = (int) $late['interest_minor'] + (int) $late['fixed_minor'];

        return 'As this invoice is now '.$days.' '.($days === 1 ? 'day' : 'days').' overdue, I’m claiming statutory interest and compensation under the '.self::ACT.': '
            .'interest of '.Money::format((int) $late['interest_minor']).' up to '.CarbonImmutable::parse($late['to'])->format('j F Y')
            .' ('.self::pctWords((string) $late['rate']).'% a year, simple; '.self::pence((int) $late['daily_minor']).' a day until it’s paid), '
            .'and a fixed sum of '.Money::format((int) $late['fixed_minor']).'. That’s '.Money::format($total).' on top of the '.Money::format((int) $late['owed_minor']).' still due.';
    }

    /**
     * Whether two sets of charges would make different reminders: one with them and one without, or another rate, start,
     * fixed sum or amount still due (a part payment since: its "on top of the £650.00 still due" would be wrong). A day's
     * more interest isn't.
     */
    public static function differs(?array $a, ?array $b): bool
    {
        if ($a === null || $b === null) {
            return ($a === null) !== ($b === null);
        }

        return (string) $a['rate'] !== (string) $b['rate'] || (string) $a['from'] !== (string) $b['from'] || (int) $a['fixed_minor'] !== (int) $b['fixed_minor']
            || (int) $a['owed_minor'] !== (int) $b['owed_minor'];
    }

    /**
     * What the to-do list and the overdue nudge say about a reminder in your Gmail drafts ($open) whose late-payment
     * charges, as Expend wrote it, aren't the ones a reminder would carry now ($now: forReminder()): it doesn't ask for
     * them yet, still asks for them, or asks for other figures. Null when they match (or neither has any).
     */
    public static function draftWords(InvoiceEmail $open, ?array $now, bool $edited): ?string
    {
        $frozen = self::fromRow($open);
        if (! self::differs($frozen, $now)) {
            return null;
        }
        $today = $now === null ? '' : ' ('.Money::format((int) $now['interest_minor'] + (int) $now['fixed_minor']).' today)';
        if ($edited) {
            return ' Your edited reminder is in your Gmail drafts, but '.match (true) {
                $frozen === null => 'Expend wrote it without the late-payment charges you ticked'.$today,
                $now === null => 'Expend wrote late-payment charges into it that won’t go in a reminder now',
                default => 'the late-payment charges Expend wrote into it no longer match'.$today,
            }.': check it there before you send it, or delete it there and write it again on the invoice’s page.';
        }

        return ' A reminder is in your Gmail drafts, but '.match (true) {
            $frozen === null => 'it doesn’t ask for the late-payment charges you ticked'.$today.' yet',
            $now === null => 'it still asks for late-payment charges that won’t go in a reminder now',
            default => 'its late-payment charges no longer match'.$today,
        }.': write it again on the invoice’s page.';
    }

    /**
     * A short mark of the paragraph these charges write ('' for none): the send sheet posts the one it showed, and
     * Expend's own email refuses to go when the charges it would carry now read differently (InvoiceMailer::send).
     */
    public static function fingerprint(?array $late, ?Invoice $invoice = null): string
    {
        return $late === null ? '' : substr(hash('sha256', self::paragraph($late, $invoice)), 0, 16);
    }

    /** For fingerprints: "{from}|{rate}|{fixed}" while the charges are ticked and ready, else null. */
    public static function stamp(Invoice $invoice): ?string
    {
        $late = self::forReminder($invoice);

        return $late === null ? null : $late['from'].'|'.$late['rate'].'|'.$late['fixed_minor'];
    }

    /** What the tick is bound to (Fingerprints inv_late_claim): the card's state and figures, and whether it's ticked. */
    public static function state(Invoice $invoice): array
    {
        $c = self::for($invoice) ?? ['state' => 'none', 'on' => false];

        return ['state' => $c['state'], 'rate' => $c['rate'] ?? null, 'from' => $c['from'] ?? null, 'fixed_minor' => $c['fixed_minor'] ?? null,
            'interest_minor' => $c['interest_minor'] ?? null, 'on' => (bool) $c['on']];
    }

    /**
     * Your tick (on) or untick, bound to the card as you saw it ($fp: Fingerprints::of(CODE, id)). Nothing is sent and
     * no draft is touched; the invoice itself never changes. Audited invoice.late_claim_added or
     * invoice.late_claim_removed. Ticking what's already ticked (two presses, two tabs) does nothing more.
     *
     * @return string the words for the toast
     *
     * @throws InvalidArgumentException with plain words when it can't (changed since: ChangedSince)
     */
    public static function tick(Invoice $invoice, bool $on, string $fp): string
    {
        return DB::transaction(function () use ($invoice, $on, $fp) {
            AuditLog::lockHead();
            // Read under lock, never written: the tick has its own row.
            $fresh = Invoice::query()->lockForUpdate()->find($invoice->id) ?? throw new InvalidArgumentException('That invoice no longer exists.');
            $claim = InvoiceLateClaim::query()->where('invoice_id', $fresh->id)->lockForUpdate()->first();
            if ($on && $claim?->isOn()) {
                return 'Already added.';
            }
            if (! $on && ! $claim?->isOn()) {
                return 'Already taken off.';
            }
            if (! hash_equals((string) Fingerprints::of(self::CODE, (string) $fresh->id), strtolower($fp))) {
                throw new ChangedSince;
            }
            $c = self::for($fresh);
            if ($on && ($c === null || $c['state'] !== 'ready')) {
                throw new InvalidArgumentException(self::notReady($c));
            }
            $after = ['interest_minor' => $c['interest_minor'] ?? null, 'fixed_minor' => $c['fixed_minor'] ?? null, 'rate' => $c['rate'] ?? null, 'from' => $c['from'] ?? null];
            if ($on) {
                $claim ??= new InvoiceLateClaim(['invoice_id' => $fresh->id]);
                $claim->forceFill(['ticked_at' => now(), 'ticked_by' => AuditContext::channel() ?? 'web', 'withdrawn_at' => null])->save();
                AuditLog::record('invoice.late_claim_added', $fresh, null, $after);

                return 'Added. Your next reminder will ask for '.Money::format((int) $c['total_minor']).' in late-payment charges.';
            }
            $claim->forceFill(['withdrawn_at' => now()])->save();
            AuditLog::record('invoice.late_claim_removed', $fresh, null, $after);

            return 'Taken off. Reminders won’t mention late-payment charges.';
        });
    }

    /**
     * Take the tick off each invoice of a client you've just said the charges don't apply to (a person, not said, or
     * their terms set their own interest), so none stays on out of sight and comes back later without a word. Inside
     * the caller's transaction, after the audit head; each audited invoice.late_claim_removed with $reason.
     *
     * @return list<string> the invoices' numbers
     */
    public static function untickForClient(Client $client, string $reason): array
    {
        $numbers = [];
        foreach (InvoiceLateClaim::query()->on()->with('invoice')->orderBy('id')->lockForUpdate()->get() as $claim) {
            $invoice = $claim->invoice;
            if ($invoice === null || IncomeClient::ofInvoice($invoice) !== (int) $client->id) {
                continue;
            }
            $claim->forceFill(['withdrawn_at' => now()])->save();
            AuditLog::record('invoice.late_claim_removed', $invoice, null, null, $reason);
            $numbers[] = (string) ($invoice->number ?? 'invoice '.$invoice->id);
        }

        return $numbers;
    }

    /** "11.75" as "11.75", "12.00" as "12", "11.50" as "11.5": a rate in words. */
    public static function pctWords(string $pct): string
    {
        return str_contains($pct, '.') ? rtrim(rtrim($pct, '0'), '.') : $pct;
    }

    /** The fixed sum for a debt (the file's bands). */
    public static function fixedSum(int $debt): int
    {
        foreach (BankRate::rules()['fixed_sums'] ?? [] as $band) {
            if ($band['below_minor'] === null || $debt < (int) $band['below_minor']) {
                return (int) $band['minor'];
            }
        }

        return 0;
    }

    /** "43p" below a pound, "less than 1p" below a penny, else "£4.36". */
    private static function pence(int $minor): string
    {
        return match (true) {
            $minor < 1 => 'less than 1p',
            $minor < 100 => $minor.'p',
            default => Money::format($minor),
        };
    }

    /** Why the charges can't be ticked now, in the card's words. */
    private static function notReady(?array $c): string
    {
        $date = isset($c['ref_date']) ? CarbonImmutable::parse($c['ref_date'])->format('j F Y') : null;

        return match ($c['state'] ?? null) {
            'provisional' => "The Bank of England rate for {$date} isn’t confirmed yet, so these can’t go in a reminder until it is.",
            'no_rate' => ($c['held'] ?? false) ? 'Held: the Bank Rate check found a difference, so these can’t go in a reminder.'
                : (isset($c['ref_date']) && $c['ref_date'] < BankRate::FIRST
                    ? 'Expend has Bank of England rates from 31 December 2022 only, so it can’t work out interest that started before 2023.'
                    : "Expend doesn’t have the Bank of England rate for {$date} yet, so it can’t work out the interest."),
            'no_dates' => 'Expend can’t tell when the payments came in, so it can’t work out the interest.',
            'paid_back' => 'You paid money back against this invoice, so chasing it would ask for money that isn’t owed.',
            'waiting' => Money::format((int) ($c['waiting_minor'] ?? 0)).' that may be for this invoice is waiting in the Inbox: decide it first, then the charges are worked out again.',
            'ask_type' => 'Say whether '.($c['client']['name'] ?? 'the client').' is a business first.',
            'no_client' => 'This invoice has no client, so Expend can’t tell whether the law allows them.',
            'person', 'own_terms', 'not_gbp' => 'Late-payment charges don’t apply to this invoice.',
            default => 'This invoice isn’t overdue with money still to come, so there’s nothing to claim.',
        };
    }

    private static function day(?CarbonInterface $today): CarbonImmutable
    {
        return CarbonImmutable::parse(($today ?? CarbonImmutable::now(self::TZ))->format('Y-m-d'));
    }
}
