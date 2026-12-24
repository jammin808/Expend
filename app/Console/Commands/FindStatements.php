<?php

namespace App\Console\Commands;

use App\Domain\Documents\NotRead;
use App\Domain\Statements\StatementReads;
use App\Domain\Statements\StatementSpotter;
use App\Domain\Statements\StatementTextParser;
use App\Models\Document;
use App\Models\StatementRead;
use Illuminate\Console\Command;
use Throwable;

/**
 * Finds bank statements among the documents you already have (filed as "other" or not read yet), by their words: each
 * one is filed as a bank statement and its lines read from its text, free and without AI. Nothing is imported: they
 * wait on the Imports page (and the to-do list) for you to check and press Import. Safe to run again: a document
 * already read, or one you said isn't a statement, is passed by.
 *
 * With --dry it only says what it found and whether the text alone reads, storing nothing.
 */
class FindStatements extends Command
{
    protected $signature = 'ledger:find-statements {--dry : Only show what would be found and read, changing nothing}';

    protected $description = 'Find bank and card statements among your documents and read their lines from the text (no AI, nothing imported)';

    public function handle(StatementReads $reads): int
    {
        $dry = (bool) $this->option('dry');
        $found = 0;
        $docs = Document::query()->where('text_status', 'extracted')->whereIn('kind', ['other', 'unknown'])
            ->whereDoesntHave('statementRead')->orderBy('id')->get();
        foreach ($docs as $doc) {
            if (! StatementSpotter::looks($doc)) {
                continue;
            }
            $found++;
            if ($dry) {
                $p = StatementTextParser::parse((string) $doc->text, StatementTextParser::hintFromName($doc->original_name));
                $this->line(sprintf('%s: %d lines, %s to %s, opening %s, closing %s%s', $doc->original_name, count($p->lines),
                    $p->periodStart?->format('Y-m-d') ?? '?', $p->periodEnd?->format('Y-m-d') ?? '?',
                    $p->openingPence ?? '?', $p->closingPence ?? '?', $p->problems ? ' — '.implode(' ', $p->problems) : ''));

                continue;
            }
            try {
                StatementSpotter::mark($doc);
                $r = $reads->prepare($doc->fresh(), false);
                NotRead::mark($doc->fresh(), NotRead::STATEMENT);
                $this->line("{$doc->original_name}: {$r->status}, ".count($r->lines ?? []).' lines');
            } catch (Throwable $e) {
                report($e);
                $this->warn("{$doc->original_name}: {$e->getMessage()}");
            }
        }
        // Statements read from their text by an older reader are read again (never one you've imported, put aside or
        // said is already all in Expend). Your choices of money in or out are kept, and used again on the new read.
        $again = 0;
        $stale = StatementRead::query()->where('method', 'text')->whereNull('dismissed_at')->whereNull('hidden_at')->whereNull('covered_at')
            ->whereHas('document', fn ($q) => $q->whereDoesntHave('importBatches', fn ($b) => $b->whereIn('status', StatementReads::LIVE_IMPORT)))->with('document')->orderBy('id')->get()
            ->filter(fn (StatementRead $r) => $r->document !== null && StatementReads::stale($r));
        foreach ($stale as $r) {
            $again++;
            if ($dry) {
                $p = StatementTextParser::parse((string) $r->document->text, StatementTextParser::hintFromName($r->document->original_name), $r->kind_chosen);
                $this->line("{$r->document->original_name}: would read again, ".count($p->lines).' lines');

                continue;
            }
            try {
                $n = $reads->prepare($r->document, false);
                $this->line("{$r->document->original_name}: read again, {$n->status}, ".count($n->lines ?? []).' lines');
            } catch (Throwable $e) {
                report($e);
                $this->warn("{$r->document->original_name}: {$e->getMessage()}");
            }
        }
        if ($again > 0) {
            $this->info($dry ? "Would read {$again} statements again with the newer reader." : "Read {$again} statements again with the newer reader.");
        }
        $this->info($found === 0 ? 'No new statements found.' : ($dry ? "Would read {$found} statements." : "Found {$found} statements. Check them on the Imports page."));

        return self::SUCCESS;
    }
}
