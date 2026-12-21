<?php

namespace App\Domain\Calendar;

use App\Domain\Audit\AuditLog;
use App\Domain\Documents\NotRead;
use App\Domain\Jobs\JobFinder;
use App\Domain\Text\Addresses;
use App\Models\CalendarEvent;
use App\Models\CalendarInvite;
use App\Models\Document;
use App\Models\GmailMessage;
use App\Models\WorkJob;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Component\VEvent;
use Sabre\VObject\Reader;
use Throwable;

/**
 * Invitation files in emails (C3: the .ics Google, Outlook and others attach), read exactly, never by AI: the file
 * lists every guest. Each entry in it is a calendar_invites row with the calendar's own key for the entry
 * (CalendarKeys, the same as the feed and Google's reading), so the email and the entry meet on the same job.
 *
 * The file's text becomes a short readable summary with every address masked ("Invitation: …", "When: …", "Where: …",
 * "From: {domain}"), so the checks can quote it. When the entry is on a job you or the rules made, the email and the file
 * go on that job by the rules (the same entry: identity, not a guess; a "Not this" is kept). A cancellation changes
 * nothing by itself (the calendar is the source for those), and a reply to your own invitation is kept, not linked. A
 * file that isn't a calendar stays a plain document.
 */
final class InviteReader
{
    public const MIMES = ['text/calendar', 'application/ics'];

    /** Entries described in a file's text, at most. */
    private const DESCRIBED = 5;

    /** Whether a file is an invitation file, by its type or its name. */
    public static function isInvite(?string $name, ?string $mime): bool
    {
        $mime = mb_strtolower(trim(explode(';', (string) $mime)[0]));

        return in_array($mime, self::MIMES, true) || str_ends_with(mb_strtolower(trim((string) $name)), '.ics');
    }

    /** Whether a kept document is an invitation file (never read with AI). */
    public static function isInviteDocument(Document $document): bool
    {
        return $document->kind !== 'email' && self::isInvite($document->original_name, $document->mime);
    }

    /**
     * Read one invitation file: its entries kept (one row each), its text made readable with addresses masked, and
     * (with no email around it) its link to the entry's job. False when it isn't a calendar (it stays a plain document,
     * its text masked).
     */
    public static function read(Document $ics): bool
    {
        try {
            $raw = (string) Storage::disk('local')->get($ics->stored_path);
            $calendar = Reader::read($raw, Reader::OPTION_FORGIVING);
        } catch (Throwable) {
            $calendar = null;
        }
        $events = $calendar instanceof VCalendar ? $calendar->select('VEVENT') : [];
        $entries = [];
        foreach ($events as $event) {
            if ($event instanceof VEvent && ($entry = self::entry($event)) !== null) {
                $entries[] = $entry;
            }
        }
        if ($entries === []) {
            // Not a calendar, or one with nothing in it: a plain document, but never with anyone's address in its text.
            if ($ics->text !== null && $ics->text !== '') {
                $ics->update(['text' => Addresses::mask((string) $ics->text)]);
            }

            return false;
        }

        $method = strtoupper(trim((string) ($calendar->METHOD ?? ''))) ?: null;
        $email = $ics->parent_id ? Document::query()->find($ics->parent_id) : null;
        $thread = $email ? GmailMessage::query()->where('document_id', $email->id)->value('thread_id') : null;
        $now = now()->format('Y-m-d H:i:s');
        foreach ($entries as $entry) {
            // An email carries the same invitation twice (inline and as invite.ics): one row per entry for the email.
            if ($email && CalendarInvite::query()->where('email_document_id', $email->id)->where('event_key', $entry['event_key'])->where('document_id', '!=', $ics->id)->exists()) {
                continue;
            }
            CalendarInvite::query()->updateOrCreate(['document_id' => $ics->id, 'event_key' => $entry['event_key']], array_diff_key($entry, ['description' => 1]) + [
                'email_document_id' => $email?->id, 'gmail_thread_id' => $thread, 'method' => $method !== null ? mb_substr($method, 0, 12) : null,
                'received_at' => ($email?->received_at ?? $ics->received_at)?->format('Y-m-d H:i:s') ?? $now,
            ]);
        }
        $ics->update(['text' => self::text($entries), 'text_status' => 'extracted', 'kind' => 'other']);
        NotRead::mark($ics, NotRead::INVITE); // read here, exactly: not "Not read yet" in Documents
        if ($email === null) {
            self::link($ics);
        }

        return true;
    }

    /**
     * After an email and its parts are kept: each invitation in it whose entry you or the rules put on a job takes the
     * email and its invitation file to that job (only those two: what else is in it is checked as any document is).
     */
    public static function linkEmail(Document $email): void
    {
        foreach (CalendarInvite::query()->where('email_document_id', $email->id)->whereNull('work_job_id')->orderBy('id')->get() as $invite) {
            self::linkInvite($invite, $email);
        }
    }

    /** An invitation file kept on its own (uploaded, or sent without an email around it). */
    private static function link(Document $ics): void
    {
        foreach (CalendarInvite::query()->where('document_id', $ics->id)->whereNull('work_job_id')->orderBy('id')->get() as $invite) {
            self::linkInvite($invite, null);
        }
    }

    private static function linkInvite(CalendarInvite $invite, ?Document $email): void
    {
        // A cancellation changes nothing by itself (the calendar says so: C4); a reply to your invitation isn't yours to file.
        if (in_array($invite->method, ['CANCEL', 'REPLY', 'COUNTER'], true)) {
            return;
        }
        $link = ChangeFacts::link($invite->event_key);
        if ($link === null || ! in_array($link->linked_by, ['you', 'rules'], true)) {
            return;
        }
        $job = WorkJob::query()->find($link->work_job_id);
        if ($job === null || $job->status === 'cancelled') {
            return;
        }
        $reason = 'The invitation for your calendar entry “'.$invite->summary.'”, which is on this job';
        $finder = app(JobFinder::class);
        $linked = false;
        foreach (array_filter([$email, Document::query()->find($invite->document_id)]) as $doc) {
            $doc->refresh();
            if ($doc->work_job_id === $job->id) {
                $linked = true;

                continue;
            }
            if ($doc->work_job_id !== null) {
                continue; // on another job: never moved by the rules
            }
            $linked = $finder->linkDocument($doc, $job, 'rules', false, null, $reason) || $linked;
        }
        if (! $linked) {
            return; // you said it isn't this job's
        }
        $before = $invite->only(['work_job_id', 'linked_by']);
        $invite->update(['work_job_id' => $job->id, 'linked_by' => 'rules']);
        AuditLog::record('calendar.invite_linked', $invite, $before, ['work_job_id' => $job->id, 'linked_by' => 'rules', 'summary' => $invite->summary],
            $reason, 'rules');
    }

    /** An email Expend kept from Gmail: its invitations learn their conversation (for the invoice's booking thread). */
    public static function inThread(Document $email, ?string $thread): void
    {
        if ($thread === null || $thread === '') {
            return;
        }
        CalendarInvite::query()->where('email_document_id', $email->id)->whereNull('gmail_thread_id')->update(['gmail_thread_id' => mb_substr($thread, 0, 100)]);
    }

    /**
     * One entry as the row keeps it, keyed as the calendar keys it.
     *
     * @return array<string, mixed>|null
     */
    private static function entry(VEvent $event): ?array
    {
        $uid = trim((string) ($event->UID ?? ''));
        if ($uid === '' || ! isset($event->DTSTART)) {
            return null;
        }
        try {
            $allDay = ! $event->DTSTART->hasTime();
            $start = $allDay ? CarbonImmutable::parse($event->DTSTART->getDateTime()->format('Y-m-d'), 'UTC')
                : CarbonImmutable::instance($event->DTSTART->getDateTime())->utc();
            $end = null;
            if (isset($event->DTEND)) {
                $end = $allDay ? CarbonImmutable::parse($event->DTEND->getDateTime()->format('Y-m-d'), 'UTC')
                    : CarbonImmutable::instance($event->DTEND->getDateTime())->utc();
            } elseif (isset($event->DURATION)) {
                $end = $start->add($event->DURATION->getDateInterval());
            }
            $rid = isset($event->{'RECURRENCE-ID'}) ? CalendarKeys::ofProperty($event->{'RECURRENCE-ID'}) : null;
        } catch (Throwable) {
            return null;
        }
        $organiser = (string) ($event->ORGANIZER ?? '');
        $domain = preg_match('/@([A-Z0-9.\-]+\.[A-Z]{2,})/i', $organiser, $m) === 1 ? mb_strtolower($m[1]) : null;
        $sequence = isset($event->SEQUENCE) && is_numeric((string) $event->SEQUENCE) ? (int) (string) $event->SEQUENCE : null;

        return [
            'uid' => mb_substr($uid, 0, 255),
            'recurrence_id' => $rid,
            'event_key' => CalendarEvent::keyFor($uid, $rid),
            'sequence' => $sequence,
            'status' => ($s = strtoupper(trim((string) ($event->STATUS ?? '')))) !== '' ? mb_substr($s, 0, 12) : null,
            'summary' => mb_substr(Addresses::mask(trim((string) ($event->SUMMARY ?? ''))), 0, 250),
            'location' => ($l = mb_substr(Addresses::mask(trim((string) ($event->LOCATION ?? ''))), 0, 250)) !== '' ? $l : null,
            'starts_at' => $start->format('Y-m-d H:i:s'),
            'ends_at' => $end?->format('Y-m-d H:i:s'),
            'all_day' => $allDay,
            'organiser_domain' => $domain !== null ? mb_substr($domain, 0, 100) : null,
            'description' => mb_substr(Addresses::mask(trim((string) ($event->DESCRIPTION ?? ''))), 0, 1000),
        ];
    }

    /** The file's readable text: what, when, where and from whom, with every address masked. */
    private static function text(array $entries): string
    {
        $blocks = [];
        foreach (array_slice($entries, 0, self::DESCRIBED) as $e) {
            $blocks[] = implode("\n", array_filter([
                'Invitation: '.($e['summary'] !== '' ? $e['summary'] : '(no title)'),
                'When: '.self::when($e),
                $e['location'] ? 'Where: '.$e['location'] : null,
                $e['organiser_domain'] ? 'From: '.$e['organiser_domain'] : null,
                $e['description'] !== '' ? $e['description'] : null,
            ]));
        }

        return implode("\n\n", $blocks);
    }

    /** "Fri 12 Mar 2027, 08:00–18:00", "Fri 12 Mar 2027" or "Fri 12 – Sat 13 Mar 2027", in UK time. */
    private static function when(array $e): string
    {
        $start = CarbonImmutable::parse($e['starts_at'], 'UTC');
        $end = $e['ends_at'] ? CarbonImmutable::parse($e['ends_at'], 'UTC') : null;
        if ($e['all_day']) {
            $last = $end !== null && $end->greaterThan($start) ? $end->subDay() : $start;

            if ($last->equalTo($start)) {
                return $start->format('D j M Y');
            }

            return $start->format($start->format('Y-m') === $last->format('Y-m') ? 'D j' : 'D j M').' – '.$last->format('D j M Y');
        }
        $start = $start->setTimezone(CalendarEvent::TZ);
        $end = $end?->setTimezone(CalendarEvent::TZ);
        if ($end === null) {
            return $start->format('D j M Y, H:i');
        }

        return $end->format('Y-m-d') === $start->format('Y-m-d')
            ? $start->format('D j M Y, H:i').'–'.$end->format('H:i')
            : $start->format('D j M Y, H:i').' – '.$end->format('D j M, H:i');
    }
}
