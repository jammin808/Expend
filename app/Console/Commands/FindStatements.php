<?php

namespace App\Console\Commands;

use App\Domain\Documents\NotRead;
use App\Domain\Statements\StatementReads;
use App\Domain\Statements\StatementSpotter;
use App\Domain\Statements\StatementTextParser;
use App\Models\Document;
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

    protected $description = 'Find bank statements among your documents and read their lines from the text (no AI, nothing imported)';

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
        $this->info($found === 0 ? 'No new bank statements found.' : ($dry ? "Would read {$found} bank statements." : "Found {$found} bank statements. Check them on the Imports page."));

        return self::SUCCESS;
    }
}
