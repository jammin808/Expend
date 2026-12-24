<?php

namespace App\Domain\Statements;

use App\Domain\Ai\AiUsage;
use App\Domain\Audit\AuditLog;
use App\Domain\Documents\AiConfig;
use App\Models\Document;
use App\Models\Setting;
use App\Models\StatementRead;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Reads a bank or credit card statement document into a StatementRead: from its text without AI first (free), and with AI only where
 * that's allowed and the text alone wasn't enough. Every line is checked against the statement's own words, and the
 * whole against its balances. Nothing is imported here: that's StatementImport, on your press.
 */
final class StatementReads
{
    public const SCAN = 'This statement is a scan, so its lines can’t be checked word for word. Download the CSV from your bank or card provider instead.';

    public const AI_OFF = 'Couldn’t read its lines from the text, and AI reading is off.';

    /** Import batches that still hold a statement's lines (an undone or discarded one doesn't). */
    public const LIVE_IMPORT = ['committed', 'quarantined'];

    /** A line dated further than this outside the statement's period isn't taken as one of its lines. */
    public const PERIOD_SLACK_DAYS = 7;

    public const OUTSIDE = 'Its date is outside the statement’s period.';

    /** A line whose direction the text alone couldn't give: you say which (Money in or Money out), or AI reads it. */
    public const UNSURE = 'Expend couldn’t tell whether this was money in or out.';

    public const DIRECTIONS = ['in' => 1, 'out' => -1];

    /** Why a statement can't be imported from PDF at all (its read's error). */
    public const CANNOT = [self::SCAN, StatementAccount::STERLING];

    public function __construct(private StatementAiReader $reader) {}

    /**
     * Its balances in words: "opening £1,000.00, closing £1,265.80" for a bank; "previous balance £512.30 owed, new
     * balance £640.10 owed" for a card (its balances are what you owe). Null when either wasn't found.
     */
    public static function balanceWords(StatementRead $r): ?string
    {
        if ($r->opening_pence === null || $r->closing_pence === null) {
            return null;
        }
        if ($r->isCard()) {
            [$open, $close] = StatementCheck::asBalances((int) $r->opening_pence, (int) $r->closing_pence, true);

            return 'previous balance '.StatementCheck::owedWords($open).', new balance '.StatementCheck::owedWords($close);
        }

        return 'opening '.Money::format($r->opening_pence).', closing '.Money::format($r->closing_pence);
    }

    /** "bank statement" or "card statement", for the words around it. */
    public static function noun(?StatementRead $r): string
    {
        return $r?->isCard() ? 'card statement' : 'bank statement';
    }

    /** Whether an AI read may be made at all: a key, and reading not switched off. */
    public static function aiAllowed(): bool
    {
        return AiConfig::ready() && Setting::get('ai_extraction') !== 'off';
    }

    /**
     * Read the statement (again only if its text changed). With $allowAi, a statement its text alone can't give is
     * read with AI too, within the month's reading budget.
     */
    public function prepare(Document $d, bool $allowAi): StatementRead
    {
        $existing = StatementRead::query()->where('document_id', $d->id)->first();
        if ($d->text_status !== 'extracted' || trim((string) $d->text) === '') {
            return $this->save($d, $existing, ['status' => 'failed', 'method' => 'text', 'error' => self::SCAN, 'lines' => [], 'text_sha' => null]);
        }
        $sha = self::textKey($d);
        $plain = hash('sha256', (string) $d->text);
        // An imported statement keeps the lines it was imported with; undo the import to read it again. So does one you
        // said is already all in Expend: press Not done after all to have it read again.
        if ($existing && ($existing->covered_at !== null || $d->importBatches()->whereIn('status', self::LIVE_IMPORT)->exists())) {
            return $existing;
        }
        // Same text: keep the read. A read from the text alone is also redone when the reader has changed since, but
        // not one whose AI read failed (redoing it would only queue the same AI read again).
        if ($existing && ($existing->text_sha === $sha || ($existing->text_sha === $plain && ($existing->method !== 'text' || self::aiFailed($existing))))) {
            return $allowAi && in_array($existing->status, ['needs_ai', 'waiting_budget'], true) && self::aiAllowed() ? $this->readWithAi($existing) : $existing;
        }

        $parsed = StatementTextParser::parse((string) $d->text, StatementTextParser::hintFromName($d->original_name), $existing?->kind_chosen);
        $read = $this->store($d, $existing, $parsed, $sha);
        if ($read === null) {
            return $existing->fresh(); // imported, or marked as all in Expend, while it was being read
        }
        AuditLog::record('statement.read', $read, null, self::audited($read), 'Read from the statement’s text', 'rule');
        if ($allowAi && $read->status === 'needs_ai' && self::aiAllowed()) {
            return $this->readWithAi($read);
        }

        return $read;
    }

    /** What a read from the text alone is keyed on: the statement's text and the version of the reader that read it. */
    public static function textKey(Document $d): string
    {
        return hash('sha256', 'reader '.StatementTextParser::VERSION."\n".(string) $d->text);
    }

    /** Whether this read was made from the text by an older reader (and so would read differently now). */
    public static function stale(StatementRead $r): bool
    {
        return $r->method === 'text' && ! self::aiFailed($r) && $r->text_sha !== null && $r->text_sha !== self::textKey($r->document);
    }

    /**
     * Read its lines with AI now (your press, or where reading happens on its own). A read an older reader made from
     * the text is read again from the text first (free): the AI read is made only if that still needs one.
     */
    public function readWithAi(StatementRead $r): StatementRead
    {
        $d = $r->document;
        if (self::stale($r)) {
            $r = $this->prepare($d, false);
            if (! in_array($r->status, ['needs_ai', 'waiting_budget'], true)) {
                return $r;
            }
        }
        if (! self::aiAllowed()) {
            $r->update(['error' => self::AI_OFF]);

            return $r->fresh();
        }
        if ($d->text_status !== 'extracted' || in_array($r->error, self::CANNOT, true)) {
            return $r;
        }
        $base = StatementTextParser::parse((string) $d->text, StatementTextParser::hintFromName($d->original_name), $r->kind_chosen);
        try {
            $parsed = $this->reader->read($d, $base);
        } catch (Throwable $e) {
            if (AiUsage::refused($e)) {
                $r->update(['status' => 'waiting_budget', 'error' => StatementAiReader::BUDGET_WORDS]);
            } else {
                report($e);
                $r->update(['status' => 'failed', 'error' => mb_substr('The AI read didn’t work: '.$e->getMessage(), 0, 1000)]);
            }

            return $r->fresh();
        }
        // Saved against the read as it is now (your money in or out choices made while the AI was reading included).
        $read = $this->store($d, $r, $parsed, hash('sha256', (string) $d->text));
        if ($read === null) {
            return $r->fresh(); // imported, or marked as all in Expend, while the AI was reading
        }
        AuditLog::record('statement.read', $read, null, self::audited($read), 'Read with AI, checked against the statement’s text', 'ai');

        return $read;
    }

    /**
     * Ground the lines, check the balances, and keep the read. The read is taken again under a lock first, so your
     * latest choices (money in or out, made while it was being read) are the ones applied; null, with nothing saved,
     * when it was imported or marked as all in Expend meanwhile. With $balancesChecked, the opening and closing
     * balances were checked against the statement's words when they were first read, so aren't looked for again.
     */
    private function store(Document $d, ?StatementRead $existing, ParsedStatement $p, ?string $sha, bool $balancesChecked = false): ?StatementRead
    {
        if ($existing === null || ! $existing->exists) {
            return $this->build($d, null, $p, $sha, $balancesChecked);
        }

        return DB::transaction(function () use ($d, $existing, $p, $sha, $balancesChecked) {
            $fresh = StatementRead::query()->whereKey($existing->id)->lockForUpdate()->first();
            if ($fresh !== null && ($fresh->covered_at !== null || $d->importBatches()->whereIn('status', self::LIVE_IMPORT)->exists())) {
                return null;
            }

            return $this->build($d, $fresh, $p, $sha, $balancesChecked);
        });
    }

    private function build(Document $d, ?StatementRead $existing, ParsedStatement $p, ?string $sha, bool $balancesChecked): StatementRead
    {
        $text = (string) $d->text;
        $hint = StatementTextParser::hintFromName($d->original_name);
        // A date printed without its year (02 Apr) gets the year the statement's period gives, whoever read it.
        foreach ($p->lines as $l) {
            self::placeYear($l, $p, $hint);
        }
        $card = $p->card;
        [$openingWords, $closingWords] = $card ? ['previous', 'new'] : ['opening', 'closing'];
        StatementGrounding::all($text, $p->lines);
        foreach ($p->lines as $l) {
            if ($l->grounded && self::outsidePeriod($l, $p, $hint)) {
                [$l->grounded, $l->note] = [false, self::OUTSIDE];
            }
        }
        // Your own choices of money in or out, on whichever lines they're for: kept through every read, and they win
        // over what the text or an AI read gave. A choice whose line isn't there any more is kept but does nothing.
        $chosen = self::applyDirections($p->lines, (array) ($existing?->directions ?? []));
        $problems = $p->problems;
        if ($balancesChecked) {
            // Checked against the statement's words when first read.
        } elseif ($p->openingPence !== null && ! StatementGrounding::balance($text, $p->openingQuote, $p->openingPence)) {
            [$p->openingPence, $problems[]] = [null, "The {$openingWords} balance wasn’t found in the statement’s words."];
        }
        if (! $balancesChecked && $p->closingPence !== null && ! StatementGrounding::balance($text, $p->closingQuote, $p->closingPence)) {
            [$p->closingPence, $problems[]] = [null, "The {$closingWords} balance wasn’t found in the statement’s words."];
        }
        $grounded = array_values(array_filter($p->lines, fn (StatementLine $l) => $l->grounded));
        $ungrounded = count($p->lines) - count($grounded);
        $check = StatementCheck::run($p->openingPence, $p->closingPence, $grounded, $p->totalInPence, $p->totalOutPence, $card);
        $notes = $check['notes'];
        if ($ungrounded > 0) {
            $notes = trim(($ungrounded === 1 ? '1 line wasn’t' : "{$ungrounded} lines weren’t").' found in the statement’s text, so '.($ungrounded === 1 ? 'it' : 'they').' can’t be imported. '.($check['status'] === 'passed' ? '' : (string) $notes));
        }
        $checkStatus = $check['status'] === 'passed' && $ungrounded === 0 ? 'passed' : 'failed';
        $unsure = count(array_filter($p->lines, fn (StatementLine $l) => $l->note === self::UNSURE));

        $status = match (true) {
            $p->foreign => 'failed',
            $p->method === 'text' && $p->lines !== [] && $checkStatus === 'passed' && $unsure === 0 && $p->openingPence !== null && $p->closingPence !== null => 'read',
            // You said money in or out on every line the text couldn't tell, and it still doesn't add up: yours to look
            // at (and held if you import it), not sent off for an AI read you didn't ask for.
            $p->method === 'text' && $chosen > 0 && $grounded !== [] && $unsure === 0 && $p->openingPence !== null && $p->closingPence !== null => 'partial',
            $p->method === 'text' => 'needs_ai',
            $grounded !== [] && $checkStatus === 'passed' => 'read',
            $grounded !== [] => 'partial',
            default => 'failed',
        };
        $error = match (true) {
            $p->foreign => StatementAccount::STERLING,
            $status === 'failed' && $p->method === 'ai' => 'The AI read found no lines that are in the statement’s text.',
            $status === 'read' => null,
            default => $problems ? implode(' ', array_unique($problems)) : null,
        };

        return $this->save($d, $existing, [
            'method' => $p->method, 'kind' => $card ? 'credit_card' : 'bank', 'status' => $status, 'bank' => $p->bank ? mb_substr($p->bank, 0, 100) : null, 'account_last4' => $p->last4, 'sort_code' => $p->sortCode,
            'period_start' => $p->periodStart?->format('Y-m-d'), 'period_end' => $p->periodEnd?->format('Y-m-d'),
            'opening_pence' => $p->openingPence, 'closing_pence' => $p->closingPence,
            'lines' => array_map(fn (StatementLine $l) => $l->toArray(), $p->lines),
            'check_status' => $p->lines === [] && $p->method === 'text' ? null : $checkStatus, 'check_notes' => $checkStatus === 'passed' ? null : $notes,
            'model' => $p->model, 'cost_usd' => $p->method === 'ai' ? (float) $p->costUsd + (float) ($existing?->cost_usd ?? 0) : $existing?->cost_usd,
            'text_sha' => $sha, 'error' => $error,
        ]);
    }

    /** A line whose printed date has no year: dated in the year the statement's period (or file name) gives. */
    private static function placeYear(StatementLine $l, ParsedStatement $p, ?CarbonImmutable $hint): void
    {
        $printed = mb_strtolower($l->dateText);
        if (preg_match('/\b(?:19|20)\d{2}\b/', $printed) || preg_match('/\b\d{1,2}[\/.\-]\d{1,2}[\/.\-]\d{2}\b/', $printed)) {
            return;
        }
        $placed = StatementTextParser::yearFor((int) $l->date->format('j'), (int) $l->date->format('n'), $p->periodStart, $p->periodEnd, $hint);
        if ($placed instanceof CarbonImmutable && ! $placed->isSameDay($l->date)) {
            $l->date = $placed;
        }
        // A card line's second date, printed the same way.
        if ($l->postedDate !== null && ! preg_match('/\b(?:19|20)\d{2}\b|\b\d{1,2}[\/.\-]\d{1,2}[\/.\-]\d{2}\b/', mb_strtolower((string) $l->postedText))) {
            $posted = StatementTextParser::yearFor((int) $l->postedDate->format('j'), (int) $l->postedDate->format('n'), $p->periodStart, $p->periodEnd, $hint);
            if ($posted instanceof CarbonImmutable) {
                $l->postedDate = $posted;
            }
        }
    }

    /**
     * Dated well outside the statement's period (or, without one, the month its file name gives). A card line made
     * weeks before (a hotel, car hire) that went through in the period is in it: only a line with every date outside
     * is outside.
     */
    private static function outsidePeriod(StatementLine $l, ParsedStatement $p, ?CarbonImmutable $hint): bool
    {
        [$from, $to] = match (true) {
            $p->periodStart !== null && $p->periodEnd !== null => [$p->periodStart->subDays(self::PERIOD_SLACK_DAYS), $p->periodEnd->addDays(self::PERIOD_SLACK_DAYS)],
            $hint !== null => [$hint->subDays(45), $hint->endOfMonth()->addDays(45)],
            default => [null, null],
        };
        if ($from === null) {
            return false;
        }
        foreach (array_filter([$l->date, $l->postedDate]) as $date) {
            if (! $date->lt($from->startOfDay()) && ! $date->gt($to->endOfDay())) {
                return false;
            }
        }

        return true;
    }

    private function save(Document $d, ?StatementRead $existing, array $values): StatementRead
    {
        $read = $existing ?? new StatementRead(['document_id' => $d->id]);
        $read->fill($values)->save();

        return $read->fresh();
    }

    /** @return array{period:?string, lines:int, check:?string, method:string, status:string, kind:string} */
    private static function audited(StatementRead $r): array
    {
        return ['period' => $r->period_start && $r->period_end ? $r->period_start->format('Y-m-d').' to '.$r->period_end->format('Y-m-d') : null,
            'lines' => count($r->lines ?? []), 'check' => $r->check_status, 'method' => $r->method, 'status' => $r->status, 'kind' => (string) $r->kind];
    }

    /**
     * You said it's a bank statement or a card statement: it's read again from its text as that (free; your money in
     * or out choices kept), and stays that through every later read, an AI read too. An account of the other kind it
     * was put in is taken off it. Refused once it's imported (undo the import first), or marked as all in Expend.
     *
     * @param  'bank'|'credit_card'  $kind
     */
    public function setKind(StatementRead $r, string $kind): StatementRead
    {
        if (! in_array($kind, ['bank', 'credit_card'], true)) {
            throw new RuntimeException('Say whether it’s a bank statement or a card statement.');
        }

        return DB::transaction(function () use ($r, $kind) {
            $r = StatementRead::query()->whereKey($r->id)->lockForUpdate()->firstOrFail();
            $d = $r->document;
            if ($d->importBatches()->whereIn('status', self::LIVE_IMPORT)->exists()) {
                throw new RuntimeException('Lines from this statement are imported. Undo the import on the Imports page first, then change it.');
            }
            if ($r->covered_at !== null) {
                throw new RuntimeException('You marked this statement as already in Expend. Press Not done after all first.');
            }
            if ($r->kind_chosen === $kind && $r->kind === $kind) {
                return $r;
            }
            $before = ['kind' => $r->kind, 'kind_chosen' => $r->kind_chosen, 'account_id' => $r->account_id, 'status' => $r->status];
            $account = $r->account_id ? $r->account : null;
            $r->update(['kind_chosen' => $kind] + ($account && $account->isCard() !== ($kind === 'credit_card') ? ['account_id' => null, 'account_chosen_by' => null] : []));
            $parsed = StatementTextParser::parse((string) $d->text, StatementTextParser::hintFromName($d->original_name), $kind);
            $read = $this->build($d, $r->fresh(), $parsed, self::textKey($d), false);
            AuditLog::record('statement.kind_set', $read, $before, ['kind' => $read->kind, 'kind_chosen' => $kind, 'account_id' => $read->account_id, 'status' => $read->status],
                $kind === 'credit_card' ? 'You said it’s a card statement' : 'You said it’s a bank statement', 'you');

            return $read;
        });
    }

    /**
     * Statements waiting to import: bank statements not imported (in any state: one you undid stays undone), not
     * dismissed and not marked as already all in Expend, oldest period first.
     *
     * @return Collection<int, Document>
     */
    public static function waiting(): Collection
    {
        return Document::query()
            ->where(fn ($q) => $q->where('kind', 'bank_statement')->orWhereHas('statementRead'))
            ->whereDoesntHave('statementRead', fn ($q) => $q->whereNotNull('dismissed_at')->orWhereNotNull('hidden_at')->orWhereNotNull('covered_at'))
            ->whereDoesntHave('importBatches')
            ->with('statementRead.account')
            ->get()
            ->sortBy(fn (Document $d) => ($d->statementRead?->period_start?->format('Y-m-d') ?? '9999').'|'.$d->original_name)
            ->values();
    }

    /** Its AI read was made and failed (found nothing in the text, or the answer couldn't be used): not read again on its own. */
    public static function aiFailed(?StatementRead $r): bool
    {
        return $r !== null && $r->status === 'failed' && ($r->method === 'ai' || str_starts_with((string) $r->error, 'The AI read'));
    }

    /**
     * What a waiting statement needs from you next: to say money in or out on lines the text couldn't tell, an AI read
     * (or budget for one), the account it's for, a look at why it doesn't add up, or nothing (ready to import).
     * 'cannot' when it can't be imported from PDF at all; 'covered' when you said it's all in Expend already.
     */
    public static function needs(?StatementRead $r): string
    {
        return match (true) {
            $r === null => 'ai_read',
            $r->covered_at !== null && $r->dismissed_at === null => 'covered',
            in_array($r->error, self::CANNOT, true) => 'cannot',
            $r->status === 'waiting_budget' => 'budget',
            $r->status === 'needs_ai' && self::unsure($r) > 0 => 'direction',
            in_array($r->status, ['needs_ai', 'failed'], true) => 'ai_read',
            StatementAccount::candidates($r)['chosen'] === null => 'account',
            $r->check_status !== 'passed' => 'check',
            default => 'ready',
        };
    }

    /** How many of its lines still need you to say money in or out. */
    public static function unsure(?StatementRead $r): int
    {
        return count(array_filter($r?->lines ?? [], fn (array $l) => ($l['note'] ?? null) === self::UNSURE && ($l['grounded'] ?? false)));
    }

    /**
     * Each line's key, for keeping your choices through a re-read: its date, its own words and its amount (either way
     * round), and which of the lines alike it is (two £3.20 coffees on one day are #1 and #2), never its place in the
     * list.
     *
     * @param  list<StatementLine>  $lines
     * @return array<int, string>
     */
    public static function keys(array $lines): array
    {
        $keys = [];
        $seen = [];
        foreach ($lines as $i => $l) {
            $words = mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $l->text)));
            $base = sha1($l->date->format('Y-m-d')."\n".$words."\n".abs($l->amountPence));
            $seen[$base] = ($seen[$base] ?? 0) + 1;
            $keys[$i] = $base.'-'.$seen[$base];
        }

        return $keys;
    }

    /**
     * @param  list<StatementLine>  $lines
     * @param  array<string, string>  $directions
     * @return int how many lines a choice was applied to
     */
    private static function applyDirections(array $lines, array $directions): int
    {
        if ($directions === []) {
            return 0;
        }
        $applied = 0;
        foreach (self::keys($lines) as $i => $key) {
            $sign = self::DIRECTIONS[$directions[$key] ?? ''] ?? null;
            if ($sign !== null) {
                $applied++;
                $lines[$i]->amountPence = $sign * abs($lines[$i]->amountPence);
                if ($lines[$i]->note === self::UNSURE) {
                    $lines[$i]->note = null;
                }
            }
        }

        return $applied;
    }

    /**
     * You said which way a line's money went (Money in or Money out), or pressed Use this on Expend's suggestion. Kept
     * on the read through every re-read, and the statement checked again with it. Refused once the statement is
     * imported (undo the import first), or marked as all in Expend already.
     *
     * @param  'in'|'out'  $direction
     */
    public function setDirection(StatementRead $r, string $key, string $direction, bool $suggested = false): StatementRead
    {
        if (! isset(self::DIRECTIONS[$direction])) {
            throw new RuntimeException('Choose Money in or Money out.');
        }

        return DB::transaction(function () use ($r, $key, $direction, $suggested) {
            $r = StatementRead::query()->whereKey($r->id)->lockForUpdate()->firstOrFail();
            $d = $r->document;
            if ($d->importBatches()->whereIn('status', self::LIVE_IMPORT)->exists()) {
                throw new RuntimeException('Lines from this statement are imported. Undo the import on the Imports page first, then change it.');
            }
            if ($r->covered_at !== null) {
                throw new RuntimeException('You marked this statement as already in Expend. Press Not done after all first.');
            }
            if ($r->dismissed_at !== null) {
                throw new RuntimeException('You said this isn’t a statement. Read it as one first.');
            }
            $lines = StatementImport::lines($r);
            $keys = self::keys($lines);
            $i = array_search($key, $keys, true);
            $directions = (array) ($r->directions ?? []);
            if ($i === false) {
                throw new RuntimeException('That line isn’t on the statement any more. Reload the page.');
            }
            if (! $lines[$i]->grounded || ($lines[$i]->note !== self::UNSURE && ! isset($directions[$key]))) {
                throw new RuntimeException('Expend already knows which way that line went. Reload the page.');
            }
            $old = $directions[$key] ?? null;
            if ($old === $direction) {
                return $r;
            }
            $before = ['line' => $key, 'direction' => $old, 'status' => $r->status, 'check' => $r->check_status];
            $r->update(['directions' => [$key => $direction] + $directions]);
            $read = $this->reapply($r->fresh());
            AuditLog::record('statement.direction_set', $read, $before, ['line' => $key, 'direction' => $direction, 'description' => $lines[$i]->description(),
                'date' => $lines[$i]->date->format('Y-m-d'), 'amount_pence' => abs($lines[$i]->amountPence), 'status' => $read->status, 'check' => $read->check_status],
                $suggested ? 'Used Expend’s suggestion: it makes the statement add up' : null, 'you');

            return $read;
        });
    }

    /**
     * Check the statement again with your choices of money in or out: from its text again (free) for a read from the
     * text, or for one read with AI, with everything that read gave as it is (its lines, balances, period and account
     * details; no new AI read).
     */
    private function reapply(StatementRead $r): StatementRead
    {
        $d = $r->document;
        $p = StatementTextParser::parse((string) $d->text, StatementTextParser::hintFromName($d->original_name), $r->kind_chosen);
        if ($r->method !== 'ai') {
            return $this->store($d, $r, $p, self::textKey($d)) ?? $r->fresh();
        }
        // The text's own totals (an AI read never gives them); everything else from the AI read as it was kept.
        $ai = new ParsedStatement(
            bank: $r->bank, last4: $r->account_last4, sortCode: $r->sort_code,
            periodStart: $r->period_start?->toImmutable()->startOfDay(), periodEnd: $r->period_end?->toImmutable()->startOfDay(),
            openingPence: $r->opening_pence, closingPence: $r->closing_pence,
            lines: StatementImport::lines($r), method: 'ai',
            problems: $r->error !== null && ! in_array($r->error, self::CANNOT, true) ? [$r->error] : [],
            totalInPence: $p->totalInPence, totalOutPence: $p->totalOutPence,
            card: $r->isCard(), foreign: $r->error === StatementAccount::STERLING,
            model: $r->model, costUsd: 0.0, kindChosen: $r->kind_chosen !== null,
        );

        return $this->store($d, $r, $ai, $r->text_sha, balancesChecked: true) ?? $r->fresh();
    }

    /**
     * Where the statement's balances settle it, the one way each unsure line can go so it adds up: line index => 'in'
     * or 'out'. Only ever shown as a suggestion, with a press to use it.
     *
     * @return array<int, string>
     */
    public static function suggestions(StatementRead $r): array
    {
        $lines = StatementImport::lines($r);
        $grounded = array_filter($lines, fn (StatementLine $l) => $l->grounded);
        $unsure = array_keys(array_filter($grounded, fn (StatementLine $l) => $l->note === self::UNSURE));
        if ($unsure === [] || count($unsure) > StatementTextParser::MAX_UNSURE || $r->opening_pence === null || $r->closing_pence === null) {
            return [];
        }
        $index = array_keys($grounded);
        $at = array_flip($index);
        $p = StatementTextParser::parse((string) $r->document?->text, StatementTextParser::hintFromName($r->document?->original_name), $r->kind_chosen);
        $signs = StatementCheck::settle($r->opening_pence, $r->closing_pence, array_values($grounded), array_map(fn (int $i) => $at[$i], $unsure),
            $p->totalInPence, $p->totalOutPence, $r->isCard());
        if ($signs === null) {
            return [];
        }
        $out = [];
        foreach ($signs as $k => $sign) {
            $out[$index[$k]] = $sign > 0 ? 'in' : 'out';
        }

        return $out;
    }
}
