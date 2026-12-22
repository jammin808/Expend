<?php

namespace App\Domain\Statements;

use App\Domain\Ai\AiUsage;
use App\Domain\Audit\AuditLog;
use App\Domain\Documents\AiConfig;
use App\Models\Document;
use App\Models\Setting;
use App\Models\StatementRead;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Reads a bank statement document into a StatementRead: from its text without AI first (free), and with AI only where
 * that's allowed and the text alone wasn't enough. Every line is checked against the statement's own words, and the
 * whole against its balances. Nothing is imported here: that's StatementImport, on your press.
 */
final class StatementReads
{
    public const SCAN = 'This statement is a scan, so its lines can’t be checked word for word. Download the CSV from your bank instead.';

    public const CARD = 'Card statements can’t be imported from PDF yet. Import the CSV from your card provider.';

    public const AI_OFF = 'Couldn’t read its lines from the text, and AI reading is off.';

    /** Import batches that still hold a statement's lines (an undone or discarded one doesn't). */
    public const LIVE_IMPORT = ['committed', 'quarantined'];

    /** A line dated further than this outside the statement's period isn't taken as one of its lines. */
    public const PERIOD_SLACK_DAYS = 7;

    public const OUTSIDE = 'Its date is outside the statement’s period.';

    /** Why a statement can't be imported from PDF at all (its read's error). */
    public const CANNOT = [self::SCAN, self::CARD, StatementAccount::STERLING];

    public function __construct(private StatementAiReader $reader) {}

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
        // An imported statement keeps the lines it was imported with; undo the import to read it again.
        if ($existing && $d->importBatches()->whereIn('status', self::LIVE_IMPORT)->exists()) {
            return $existing;
        }
        // Same text: keep the read. A read from the text alone is also redone when the reader has changed since, but
        // not one whose AI read failed (redoing it would only queue the same AI read again).
        if ($existing && ($existing->text_sha === $sha || ($existing->text_sha === $plain && ($existing->method !== 'text' || self::aiFailed($existing))))) {
            return $allowAi && in_array($existing->status, ['needs_ai', 'waiting_budget'], true) && self::aiAllowed() ? $this->readWithAi($existing) : $existing;
        }

        $parsed = StatementTextParser::parse((string) $d->text, StatementTextParser::hintFromName($d->original_name));
        $read = $this->store($d, $existing, $parsed, $sha);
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

    /** Read its lines with AI now (your press, or where reading happens on its own). */
    public function readWithAi(StatementRead $r): StatementRead
    {
        $d = $r->document;
        if (! self::aiAllowed()) {
            $r->update(['error' => self::AI_OFF]);

            return $r->fresh();
        }
        if ($d->text_status !== 'extracted' || in_array($r->error, self::CANNOT, true)) {
            return $r;
        }
        $base = StatementTextParser::parse((string) $d->text, StatementTextParser::hintFromName($d->original_name));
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
        $read = $this->store($d, $r, $parsed, hash('sha256', (string) $d->text));
        AuditLog::record('statement.read', $read, null, self::audited($read), 'Read with AI, checked against the statement’s text', 'ai');

        return $read;
    }

    /** Ground the lines, check the balances, and keep the read. */
    private function store(Document $d, ?StatementRead $existing, ParsedStatement $p, ?string $sha): StatementRead
    {
        $text = (string) $d->text;
        $hint = StatementTextParser::hintFromName($d->original_name);
        // A date printed without its year (02 Apr) gets the year the statement's period gives, whoever read it.
        foreach ($p->lines as $l) {
            self::placeYear($l, $p, $hint);
        }
        StatementGrounding::all($text, $p->lines);
        foreach ($p->lines as $l) {
            if ($l->grounded && self::outsidePeriod($l, $p, $hint)) {
                [$l->grounded, $l->note] = [false, self::OUTSIDE];
            }
        }
        $problems = $p->problems;
        if ($p->openingPence !== null && ! StatementGrounding::balance($text, $p->openingQuote, $p->openingPence)) {
            [$p->openingPence, $problems[]] = [null, 'The opening balance wasn’t found in the statement’s words.'];
        }
        if ($p->closingPence !== null && ! StatementGrounding::balance($text, $p->closingQuote, $p->closingPence)) {
            [$p->closingPence, $problems[]] = [null, 'The closing balance wasn’t found in the statement’s words.'];
        }
        $grounded = array_values(array_filter($p->lines, fn (StatementLine $l) => $l->grounded));
        $ungrounded = count($p->lines) - count($grounded);
        $check = StatementCheck::run($p->openingPence, $p->closingPence, $grounded, $p->totalInPence, $p->totalOutPence);
        $notes = $check['notes'];
        if ($ungrounded > 0) {
            $notes = trim(($ungrounded === 1 ? '1 line wasn’t' : "{$ungrounded} lines weren’t").' found in the statement’s text, so '.($ungrounded === 1 ? 'it' : 'they').' can’t be imported. '.($check['status'] === 'passed' ? '' : (string) $notes));
        }
        $checkStatus = $check['status'] === 'passed' && $ungrounded === 0 ? 'passed' : 'failed';
        $unsure = count(array_filter($p->lines, fn (StatementLine $l) => $l->note === 'Expend couldn’t tell whether this was money in or out.'));

        $status = match (true) {
            $p->card, $p->foreign => 'failed',
            $p->method === 'text' && $p->lines !== [] && $checkStatus === 'passed' && $unsure === 0 && $p->openingPence !== null && $p->closingPence !== null => 'read',
            $p->method === 'text' => 'needs_ai',
            $grounded !== [] && $checkStatus === 'passed' => 'read',
            $grounded !== [] => 'partial',
            default => 'failed',
        };
        $error = match (true) {
            $p->card => self::CARD,
            $p->foreign => StatementAccount::STERLING,
            $status === 'failed' && $p->method === 'ai' => 'The AI read found no lines that are in the statement’s text.',
            $status === 'read' => null,
            default => $problems ? implode(' ', array_unique($problems)) : null,
        };

        return $this->save($d, $existing, [
            'method' => $p->method, 'status' => $status, 'bank' => $p->bank ? mb_substr($p->bank, 0, 100) : null, 'account_last4' => $p->last4, 'sort_code' => $p->sortCode,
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
    }

    /** Dated well outside the statement's period (or, without one, the month its file name gives). */
    private static function outsidePeriod(StatementLine $l, ParsedStatement $p, ?CarbonImmutable $hint): bool
    {
        [$from, $to] = match (true) {
            $p->periodStart !== null && $p->periodEnd !== null => [$p->periodStart->subDays(self::PERIOD_SLACK_DAYS), $p->periodEnd->addDays(self::PERIOD_SLACK_DAYS)],
            $hint !== null => [$hint->subDays(45), $hint->endOfMonth()->addDays(45)],
            default => [null, null],
        };

        return $from !== null && ($l->date->lt($from->startOfDay()) || $l->date->gt($to->endOfDay()));
    }

    private function save(Document $d, ?StatementRead $existing, array $values): StatementRead
    {
        $read = $existing ?? new StatementRead(['document_id' => $d->id]);
        $read->fill($values)->save();

        return $read->fresh();
    }

    /** @return array{period:?string, lines:int, check:?string, method:string, status:string} */
    private static function audited(StatementRead $r): array
    {
        return ['period' => $r->period_start && $r->period_end ? $r->period_start->format('Y-m-d').' to '.$r->period_end->format('Y-m-d') : null,
            'lines' => count($r->lines ?? []), 'check' => $r->check_status, 'method' => $r->method, 'status' => $r->status];
    }

    /**
     * Statements waiting to import: bank statements not imported (in any state: one you undid stays undone) and not
     * dismissed, oldest period first.
     *
     * @return Collection<int, Document>
     */
    public static function waiting(): Collection
    {
        return Document::query()
            ->where(fn ($q) => $q->where('kind', 'bank_statement')->orWhereHas('statementRead'))
            ->whereDoesntHave('statementRead', fn ($q) => $q->whereNotNull('dismissed_at')->orWhereNotNull('hidden_at'))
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
     * What a waiting statement needs from you next: an AI read (or budget for one), the account it's for, a look at why
     * it doesn't add up, or nothing (ready to import). 'cannot' when it can't be imported from PDF at all.
     */
    public static function needs(?StatementRead $r): string
    {
        return match (true) {
            $r === null => 'ai_read',
            in_array($r->error, self::CANNOT, true) => 'cannot',
            $r->status === 'waiting_budget' => 'budget',
            in_array($r->status, ['needs_ai', 'failed'], true) => 'ai_read',
            StatementAccount::candidates($r)['chosen'] === null => 'account',
            $r->check_status !== 'passed' => 'check',
            default => 'ready',
        };
    }
}
