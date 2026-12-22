<?php

namespace App\Domain\Documents;

use App\Models\Document;

/**
 * A document that needs no AI read, labelled so (status 'skipped', the reason kept in error) instead of sitting as "Not
 * read yet" for ever: a booking email the travel reader read (Travel\TravelReader, into Stays & travel), the files that
 * came with it, a calendar file read exactly (Calendar\InviteReader), and mail you said isn't work (a newsletter or an
 * offer). Only a document still new (or queued) is labelled: one read with AI keeps its read. A file can still be read
 * with AI on a press (not a calendar file); the daily and hourly reads pass a labelled one by.
 */
final class NotRead
{
    public const STATUS = 'skipped';

    public const TRAVEL = 'Read as a booking or receipt: see Stays & travel.';

    public const TRAVEL_FILE = 'Came with a booking email read in Stays & travel.';

    public const INVITE = 'A calendar file: read exactly, without AI.';

    public const STATEMENT = 'A bank statement: its lines are read for importing (Imports).';

    public const NOT_WORK = 'A newsletter or an offer, not work: not worth an AI read.';

    /** The statuses a label may replace: never a read, a failure, a hold or a read waiting for the AI budget. */
    private const LABELLABLE = ['new', 'queued'];

    /** Label one document; true when it was labelled. */
    public static function mark(Document $document, string $reason): bool
    {
        if (! in_array($document->status, self::LABELLABLE, true)) {
            return false;
        }
        $document->update(['status' => self::STATUS, 'error' => $reason]);

        return true;
    }

    /**
     * A booking email the travel reader has read: the email, and, when it found a booking there ($withFiles), the files
     * that came with it still unread (the tickets and confirmations of that booking). When it found none, the files are
     * left as they are: a hotel's events team can send a PO, and the reads still pick it up. Returns how many were
     * labelled.
     */
    public static function travelEmail(Document $email, bool $withFiles): int
    {
        $n = self::mark($email, self::TRAVEL) ? 1 : 0;
        if (! $withFiles) {
            return $n;
        }
        foreach ($email->children()->whereIn('status', self::LABELLABLE)->get() as $file) {
            $n += self::mark($file, self::TRAVEL_FILE) ? 1 : 0;
        }

        return $n;
    }
}
