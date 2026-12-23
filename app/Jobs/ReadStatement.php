<?php

namespace App\Jobs;

use App\Domain\Statements\StatementReads;
use App\Models\Document;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Reads one waiting bank statement's lines with AI, in the worker ("Read all with AI" on the Imports page), within the
 * month's reading budget. Nothing is imported: the statement waits for your press on its page.
 */
class ReadStatement implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 600;

    /** One read of a statement queued at a time: pressing again doesn't read it twice. */
    public int $uniqueFor = 900;

    public function __construct(public int $documentId) {}

    public function uniqueId(): string
    {
        return (string) $this->documentId;
    }

    public function handle(StatementReads $reads): void
    {
        $document = Document::query()->find($this->documentId);
        if (! $document || ! StatementReads::aiAllowed() || $document->importBatches()->exists()) {
            return;
        }
        $read = $document->statementRead;
        if ($read?->dismissed_at || $read?->hidden_at) {
            return;
        }
        if (! $read) {
            $reads->prepare($document, true);
        } elseif (in_array(StatementReads::needs($read), ['ai_read', 'budget', 'direction'], true)) {
            $reads->readWithAi($read);
        }
    }
}
