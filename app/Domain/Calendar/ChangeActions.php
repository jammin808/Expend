<?php

namespace App\Domain\Calendar;

use App\Domain\Audit\AuditLog;
use App\Domain\Intel\AuditContext;
use App\Domain\Intel\Detectors\CalendarChanges;
use App\Domain\Jobs\JobDays;
use App\Domain\Jobs\JobFinder;
use App\Domain\Jobs\Opportunities;
use App\Domain\Todo\Dismissals;
use App\Domain\Todo\TodoActions;
use App\Jobs\FetchCalendarAttachments;
use App\Models\AuditEvent;
use App\Models\CalendarAttachment;
use App\Models\CalendarEventVersion;
use App\Models\Document;
use App\Models\JobDay;
use App\Models\WorkJob;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The buttons on "From your calendar" (Stage C, design section 15), run by TodoActions for the codes cal, calpo and
 * calfile. Each press does only what its item showed, is yours in the history, and is safe to repeat: something
 * already dealt with says so (ModelNotFoundException: "That's already been dealt with") and changes nothing. Nothing
 * here touches your calendar: Expend never changes, moves or answers your own entries.
 *
 *  - cal {version}:move | unmove | keep | cancel | dropday | undropday | confirm | unconfirm
 *  - calpo {document}:{version}:link | unlink | no
 *  - calfile {attachment}:retry | skip | unskip
 */
final class ChangeActions
{
    public const CODES = ['cal', 'calpo', 'calfile'];

    private const CAL = ['move', 'unmove', 'keep', 'cancel', 'dropday', 'undropday', 'confirm', 'unconfirm'];

    private const CALPO = ['link', 'unlink', 'no'];

    private const CALFILE = ['retry', 'skip', 'unskip'];

    public function __construct(private JobFinder $finder, private Opportunities $opportunities) {}

    /**
     * The parts of a button's id: [version, verb] for cal, [document, version, verb] for calpo, [attachment, verb] for
     * calfile. Null when it isn't one.
     *
     * @return list<int|string>|null
     */
    public static function parse(string $code, string $id): ?array
    {
        return match ($code) {
            'cal' => preg_match('/^(\d+):([a-z]+)$/', $id, $m) === 1 && in_array($m[2], self::CAL, true) ? [(int) $m[1], $m[2]] : null,
            'calpo' => preg_match('/^(\d+):(\d+):([a-z]+)$/', $id, $m) === 1 && in_array($m[3], self::CALPO, true) ? [(int) $m[1], (int) $m[2], $m[3]] : null,
            'calfile' => preg_match('/^(\d+):([a-z]+)$/', $id, $m) === 1 && in_array($m[2], self::CALFILE, true) ? [(int) $m[1], $m[2]] : null,
            default => null,
        };
    }

    /** @return string what happened, for the toast */
    public function run(string $code, string $id): string
    {
        $p = self::parse($code, $id) ?? throw new InvalidArgumentException('Unknown action.');

        return match ($code) {
            'cal' => $this->cal(CalendarEventVersion::query()->findOrFail($p[0]), $p[1]),
            'calpo' => $this->calpo(Document::query()->findOrFail($p[0]), CalendarEventVersion::query()->findOrFail($p[1]), $p[2]),
            'calfile' => $this->calfile(CalendarAttachment::query()->findOrFail($p[0]), $p[1]),
        };
    }

    // ---------------------------------------------------------------- cal

    private function cal(CalendarEventVersion $v, string $verb): string
    {
        return match ($verb) {
            'move' => $this->move($v),
            'unmove' => $this->unmove($v),
            'keep' => $this->keep($v),
            'cancel' => $this->cancel($v),
            'dropday' => $this->dropDay($v),
            'undropday' => $this->undropDay($v),
            'confirm' => $this->confirm($v),
            'unconfirm' => $this->unconfirm($v),
        };
    }

    /** The finding key Keep hides: the moved item, or the cancelled-or-gone one. */
    public static function keyOf(CalendarEventVersion $v): string
    {
        return $v->missing_since !== null ? CalendarChanges::goneKey($v->id) : CalendarChanges::movedKey($v->id);
    }

    /** Move the job: its days become the entry's, in one go (JobDays::moveToEntry). */
    private function move(CalendarEventVersion $v): string
    {
        return DB::transaction(function () use ($v) {
            AuditLog::lockHead();
            $m = ChangeFacts::moved($v->fresh());
            if ($m === null) {
                throw (new ModelNotFoundException)->setModel(CalendarEventVersion::class, [$v->id]); // the job's days match the entry now
            }
            $job = WorkJob::query()->lockForUpdate()->findOrFail($m['job']->id);
            if (($why = CalendarChanges::notOneTap($job, $m['j'])) !== null) {
                throw new InvalidArgumentException($why);
            }
            JobDays::moveToEntry($job, $m['j'], ChangeFacts::entry($v), $m['e'],
                'You pressed Move the job: “'.mb_substr((string) $v->summary, 0, 80).'” moved in your calendar', ['moved_version' => $v->id]);

            return 'Moved: '.$job->title.' is now '.ChangeFacts::span($m['e']).'.';
        });
    }

    /** The last Move the job pressed on this version and not undone since: its history entry. */
    public static function lastMove(CalendarEventVersion $v): ?AuditEvent
    {
        return self::lastPress($v, 'moved_version', 'unmoved_version');
    }

    /** The last Take that day off the job pressed on this version and not undone since: its history entry. */
    public static function lastDrop(CalendarEventVersion $v): ?AuditEvent
    {
        return self::lastPress($v, 'dropped_version', 'undropped_version');
    }

    private static function lastPress(CalendarEventVersion $v, string $done, string $undone): ?AuditEvent
    {
        $link = ChangeFacts::link($v->event_key);
        if ($link === null) {
            return null;
        }
        foreach (AuditEvent::query()->where('action', 'job.days_changed')->where('subject_type', 'WorkJob')->where('subject_id', $link->work_job_id)
            ->orderByDesc('id')->limit(50)->get(['id', 'after']) as $event) {
            if ((int) ($event->after[$undone] ?? 0) === $v->id) {
                return null;
            }
            if ((int) ($event->after[$done] ?? 0) === $v->id) {
                return $event;
            }
        }

        return null;
    }

    /** Undo of Move the job: the days it took off come back, and the ones it added go (unless you've changed them). */
    private function unmove(CalendarEventVersion $v): string
    {
        return DB::transaction(function () use ($v) {
            AuditLog::lockHead();
            $event = self::lastMove($v) ?? throw (new ModelNotFoundException)->setModel(CalendarEventVersion::class, [$v->id]);
            $job = WorkJob::query()->lockForUpdate()->findOrFail(ChangeFacts::link($v->event_key)->work_job_id);
            JobDays::moveBack($job, (array) ($event->after['moved_from'] ?? []), (array) ($event->after['added'] ?? []), $v->event_key,
                'You undid Move the job', ['unmoved_version' => $v->id]);

            return 'Undone: '.$job->title.' is on '.ChangeFacts::span($job->fresh()->workDates()).' again.';
        });
    }

    /** Keep: the job stays as it is, and this change isn't asked about again (a later change is). */
    private function keep(CalendarEventVersion $v): string
    {
        $key = self::keyOf($v);
        if (Dismissals::hiddenNow($key) !== null) {
            throw (new ModelNotFoundException)->setModel(CalendarEventVersion::class, [$v->id]);
        }
        $moved = $v->missing_since === null ? ChangeFacts::moved($v) : null;
        $gone = $v->missing_since !== null ? ChangeFacts::gone($v) : null;
        $one = $gone !== null ? ChangeFacts::oneOfSeveral($gone['job'], $v) : null;
        Dismissals::dismiss($key, null, CalendarChanges::KEPT, AuditContext::channel() ?? 'web');

        return match (true) {
            $moved !== null => 'Kept: '.$moved['job']->title.' stays on '.ChangeFacts::span($moved['j_dates']).'. I won’t ask about this change again.',
            $one !== null && $one['held']->isNotEmpty() => 'Kept: '.$gone['job']->title.' keeps '
                .ChangeFacts::span($one['held']->map(fn (JobDay $d) => $d->on_date->format('Y-m-d'))->all()).'. I won’t ask about this again.',
            $gone !== null => 'Kept: '.$gone['job']->title.' stays booked. I won’t ask about this again.',
            default => 'Kept. I won’t ask about this change again.',
        };
    }

    /**
     * Take that day off the job: one entry of a job over several went from your calendar while the others are still
     * there. Only that entry's days come off (JobDays::moveToEntry with no new days); the job stays booked.
     */
    private function dropDay(CalendarEventVersion $v): string
    {
        return DB::transaction(function () use ($v) {
            AuditLog::lockHead();
            $v = $v->fresh();
            $gone = ChangeFacts::gone($v);
            $one = $gone !== null && $gone['job']->status === 'booked' ? ChangeFacts::oneOfSeveral($gone['job'], $v) : null;
            if ($one === null || $one['held']->isEmpty() || $one['left'] === []) {
                throw (new ModelNotFoundException)->setModel(CalendarEventVersion::class, [$v->id]); // taken off already, or nothing left to take
            }
            $job = WorkJob::query()->lockForUpdate()->findOrFail($gone['job']->id);
            if (($why = CalendarChanges::notOneTap($job, $one['held'])) !== null) {
                throw new InvalidArgumentException($why);
            }
            $dates = $one['held']->map(fn (JobDay $d) => $d->on_date->format('Y-m-d'))->all();
            JobDays::moveToEntry($job, $one['held'], ChangeFacts::entry($v), [],
                'You pressed Take '.(count($dates) === 1 ? 'that day' : 'those days').' off the job: “'.mb_substr((string) $v->summary, 0, 80).'” '
                .($v->missing_why === 'cancelled' ? 'was cancelled' : 'went').' in your calendar', ['dropped_version' => $v->id]);

            return 'Taken off: '.$job->title.' no longer has '.ChangeFacts::span($dates).'; it’s on '.ChangeFacts::span($job->fresh()->workDates()).'.';
        });
    }

    /** Undo of Take that day off the job: the days come back as they were. */
    private function undropDay(CalendarEventVersion $v): string
    {
        return DB::transaction(function () use ($v) {
            AuditLog::lockHead();
            $event = self::lastDrop($v) ?? throw (new ModelNotFoundException)->setModel(CalendarEventVersion::class, [$v->id]);
            $job = WorkJob::query()->lockForUpdate()->findOrFail(ChangeFacts::link($v->event_key)->work_job_id);
            JobDays::moveBack($job, (array) ($event->after['moved_from'] ?? []), [], $v->event_key, 'You undid Take that day off the job', ['undropped_version' => $v->id]);

            return 'Undone: '.$job->title.' is on '.ChangeFacts::span($job->fresh()->workDates()).' again.';
        });
    }

    /** Mark cancelled: asks what they still owe, as "Cancelled" does on a job (the follow-up offers the answers). */
    private function cancel(CalendarEventVersion $v): string
    {
        $gone = ChangeFacts::gone($v);
        if ($gone === null || $gone['job']->status !== 'booked') {
            throw (new ModelNotFoundException)->setModel(CalendarEventVersion::class, [$v->id]);
        }

        $job = $gone['job'];

        return 'Do they owe you anything for '.$job->title.'? For a cancellation fee, give it on the job’s page: '.url('/jobs/'.$job->id.'#cancel');
    }

    /** Mark confirmed: the hold you said yes to in your calendar is confirmed (on its job, or waiting to be one). */
    private function confirm(CalendarEventVersion $v): string
    {
        $found = ChangeFacts::accepted($v) ?? throw (new ModelNotFoundException)->setModel(CalendarEventVersion::class, [$v->id]);
        $o = $found['opportunity'];
        if ($found['job'] !== null) {
            $this->opportunities->confirmLink($o, 'you');

            return 'Confirmed: '.$found['job']->title.'.';
        }
        $this->opportunities->markConfirmed($o, 'you', 'You said yes to “'.mb_substr((string) $v->summary, 0, 80).'” in your calendar');

        return 'Confirmed: '.($o->title ?: $v->summary).'. Add it as a job when you’re ready.';
    }

    private function unconfirm(CalendarEventVersion $v): string
    {
        $found = ChangeFacts::accepted($v, null, true) ?? throw (new ModelNotFoundException)->setModel(CalendarEventVersion::class, [$v->id]);
        $this->opportunities->unconfirm($found['opportunity'], 'you');

        return 'Undone: it’s pencilled again.';
    }

    // ---------------------------------------------------------------- calpo

    private function calpo(Document $doc, CalendarEventVersion $v, string $verb): string
    {
        $link = ChangeFacts::link($v->event_key) ?? throw (new ModelNotFoundException)->setModel(CalendarEventVersion::class, [$v->id]);
        $job = WorkJob::query()->findOrFail($link->work_job_id);
        $po = trim((string) ($doc->extraction['po']['po_number'] ?? ''));
        $name = $po !== '' ? 'PO '.$po : 'the PO';

        return match ($verb) {
            'link' => $this->linkPo($doc, $job, $v, $name),
            'unlink' => $this->unlinkPo($doc, $job, $name),
            'no' => $this->notThis($doc, $job, $name),
        };
    }

    private function linkPo(Document $doc, WorkJob $job, CalendarEventVersion $v, string $name): string
    {
        if ($doc->work_job_id === $job->id) {
            throw (new ModelNotFoundException)->setModel(Document::class, [$doc->id]);
        }
        if ($doc->work_job_id !== null) {
            throw new InvalidArgumentException('It’s on another job now. Open the document to move it.');
        }
        $this->finder->linkDocument($doc, $job, 'you', true, null, 'You linked it: its date matches your calendar entry “'.mb_substr((string) $v->summary, 0, 80).'”');

        return 'Linked: '.$name.' is on '.$job->title.' now.';
    }

    private function unlinkPo(Document $doc, WorkJob $job, string $name): string
    {
        if ($doc->work_job_id !== $job->id) {
            throw (new ModelNotFoundException)->setModel(Document::class, [$doc->id]);
        }
        $before = collect([$doc, ...$doc->children()->get()])->mapWithKeys(fn (Document $d) => [$d->id => $d->job_rejected ?? []])->all();
        DB::transaction(function () use ($doc, $job, $before) {
            $this->finder->linkDocument($doc, null, 'you', true, null, 'Undo of Link them');
            // Back as it was: not on the job, and not "not this job" either (an unlink of your own would say so).
            foreach (Document::query()->whereIn('id', array_keys($before))->get() as $d) {
                if (! in_array($job->id, $before[$d->id], true) && in_array($job->id, $d->job_rejected ?? [], true)) {
                    $d->update(['job_rejected' => array_values(array_diff($d->job_rejected, [$job->id])) ?: null]);
                }
            }
        });

        return 'Undone: '.$name.' isn’t on '.$job->title.' any more.';
    }

    private function notThis(Document $doc, WorkJob $job, string $name): string
    {
        if (in_array($job->id, $doc->job_rejected ?? [], true)) {
            throw (new ModelNotFoundException)->setModel(Document::class, [$doc->id]);
        }
        $this->finder->rejectDocumentFor($doc, $job, 'Not this (calendar)');

        return 'Got it: '.$name.' isn’t for '.$job->title.'. It won’t be suggested for it again.';
    }

    // ---------------------------------------------------------------- calfile

    private function calfile(CalendarAttachment $file, string $verb): string
    {
        $title = ChangeFacts::title($file);

        return match ($verb) {
            'retry' => $this->retry($file),
            'skip' => $this->skip($file, $title),
            'unskip' => $this->unskip($file, $title),
        };
    }

    /** Try again: fetched afresh in a minute, as a new file would be. */
    private function retry(CalendarAttachment $file): string
    {
        if (in_array($file->status, ['fetched', 'waiting'], true)) {
            throw (new ModelNotFoundException)->setModel(CalendarAttachment::class, [$file->id]);
        }
        $file->update(['status' => 'waiting', 'tries' => 0, 'error' => null, 'skipped_why' => null]);
        FetchCalendarAttachments::dispatch();

        return 'Trying again now: if it opens, it’ll appear on the job.';
    }

    /** Not needed: never asked about again (unless you undo it). */
    private function skip(CalendarAttachment $file, string $title): string
    {
        if ($file->status === 'skipped' && $file->skipped_why === 'you') {
            throw (new ModelNotFoundException)->setModel(CalendarAttachment::class, [$file->id]);
        }
        $before = $file->only(['status', 'skipped_why']);
        $file->update(['status' => 'skipped', 'skipped_why' => 'you']);
        AuditLog::record('calendar.file_skipped', $file, $before, $file->only(['status', 'skipped_why']) + ['title' => $title], 'Not needed');

        return 'OK: Expend won’t ask about “'.$title.'” again.';
    }

    private function unskip(CalendarAttachment $file, string $title): string
    {
        if ($file->status !== 'skipped' || $file->skipped_why !== 'you') {
            throw (new ModelNotFoundException)->setModel(CalendarAttachment::class, [$file->id]);
        }
        $before = $file->only(['status', 'skipped_why']);
        $file->update(['status' => 'not_shared', 'skipped_why' => null]);
        AuditLog::record('calendar.file_unskipped', $file, $before, $file->only(['status', 'skipped_why']) + ['title' => $title], 'Undo of Not needed');

        return 'Undone: “'.$title.'” is back on the list.';
    }

    // ---------------------------------------------------------------- after a press, and what a press is bound to

    /**
     * What to offer after a press (TodoActions::followUp's shape): Undo where it can be undone, the job to open after a
     * move, "Add it as a job" after confirming a hold that isn't one, and the cancel question's answers.
     *
     * @return list<array>
     */
    public static function followUp(string $code, string $id): array
    {
        $p = self::parse($code, $id);
        if ($p === null) {
            return [];
        }
        if ($code === 'calpo') {
            return $p[2] === 'link' && ($doc = Document::query()->find($p[0])) !== null && $doc->work_job_id !== null ? [['Undo', 'calpo', $p[0].':'.$p[1].':unlink']] : [];
        }
        if ($code === 'calfile') {
            return $p[1] === 'skip' ? [['Undo', 'calfile', $p[0].':unskip']] : [];
        }
        $v = CalendarEventVersion::query()->find($p[0]);
        if ($v === null) {
            return [];
        }

        return match ($p[1]) {
            'move' => self::lastMove($v) !== null && ($link = ChangeFacts::link($v->event_key)) !== null
                ? [['Undo', 'cal', $v->id.':unmove'], ['url' => url('/jobs/'.$link->work_job_id), 'text' => 'Open the job']] : [],
            'keep' => Dismissals::hiddenNow(self::keyOf($v)) !== null ? [['Undo', 'todo_undo', self::keyOf($v)]] : [],
            'dropday' => self::lastDrop($v) !== null && ($link = ChangeFacts::link($v->event_key)) !== null
                ? [['Undo', 'cal', $v->id.':undropday'], ['url' => url('/jobs/'.$link->work_job_id.'#days'), 'text' => 'Open the job']] : [],
            'cancel' => ($gone = ChangeFacts::gone($v)) !== null ? TodoActions::followUp('job_cancel', (string) $gone['job']->id) : [],
            'confirm' => ($found = ChangeFacts::accepted($v, null, true)) !== null && $found['opportunity']->status === 'confirmed'
                ? array_values(array_filter([$found['job'] === null ? ['Add it as a job', 'opp_add', (string) $found['opportunity']->id] : null, ['Undo', 'cal', $v->id.':unconfirm']]))
                : [],
            default => [],
        };
    }

    /** What a press acts on, as it matters (Fingerprints::state()); null when it's gone. */
    public static function state(string $code, string $id): mixed
    {
        $p = self::parse($code, $id);
        if ($p === null) {
            return null;
        }
        if ($code === 'calfile') {
            return CalendarAttachment::query()->find($p[0])?->only(['status', 'tries', 'skipped_why', 'gone_at']);
        }
        $v = CalendarEventVersion::query()->find($code === 'cal' ? $p[0] : $p[1]);
        if ($v === null) {
            return null;
        }
        $version = [$v->content_sha1, $v->superseded_at?->getTimestamp(), $v->missing_since?->getTimestamp()];
        $link = ChangeFacts::link($v->event_key);
        if ($code === 'calpo') {
            $doc = Document::query()->find($p[0]);

            return $doc ? ['doc' => [$doc->work_job_id, $doc->job_rejected, $doc->job_linked_by], 'version' => $version, 'link' => $link?->work_job_id] : null;
        }
        if (in_array($p[1], ['confirm', 'unconfirm'], true)) {
            $o = ChangeFacts::accepted($v, null, true)['opportunity'] ?? null;

            return ['version' => $version, 'opportunity' => $o?->only(['id', 'status', 'work_job_id', 'decided_by'])];
        }
        $job = $link ? WorkJob::query()->find($link->work_job_id) : null;

        return ['version' => $version, 'link' => $link?->work_job_id, 'job' => $job?->status,
            'days' => $job ? JobDay::query()->where('work_job_id', $job->id)->orderBy('on_date')->get()
                ->map(fn (JobDay $d) => [$d->on_date->format('Y-m-d'), $d->source, $d->calendar_key])->all() : null];
    }

    /** Whether a press has been dealt with since (Fingerprints::settled()): its own repeat check then says so. */
    public static function settled(string $code, string $id): bool
    {
        $p = self::parse($code, $id);
        if ($p === null) {
            return false;
        }
        if ($code === 'calfile') {
            $file = CalendarAttachment::query()->find($p[0]);

            return $file !== null && match ($p[1]) {
                'retry' => in_array($file->status, ['fetched', 'waiting'], true),
                'skip' => $file->status === 'skipped' && $file->skipped_why === 'you',
                default => ! ($file->status === 'skipped' && $file->skipped_why === 'you'),
            };
        }
        $v = CalendarEventVersion::query()->find($code === 'cal' ? $p[0] : $p[1]);
        if ($v === null) {
            return false;
        }
        if ($code === 'calpo') {
            $doc = Document::query()->find($p[0]);
            $job = ChangeFacts::link($v->event_key)?->work_job_id;

            return $doc !== null && $job !== null && match ($p[2]) {
                'link' => $doc->work_job_id === $job,
                'unlink' => $doc->work_job_id === null,
                default => in_array($job, $doc->job_rejected ?? [], true),
            };
        }

        return match ($p[1]) {
            'move' => $v->superseded_at === null && $v->missing_since === null && ChangeFacts::link($v->event_key) !== null && ChangeFacts::moved($v) === null,
            'unmove' => self::lastMove($v) === null,
            'dropday' => self::lastDrop($v) !== null,
            'undropday' => self::lastDrop($v) === null,
            'keep' => Dismissals::hiddenNow(self::keyOf($v)) !== null,
            'cancel' => ($link = ChangeFacts::link($v->event_key)) !== null && WorkJob::query()->whereKey($link->work_job_id)->value('status') === 'cancelled',
            'confirm' => ($o = ChangeFacts::accepted($v, null, true)['opportunity'] ?? null) !== null && $o->status === 'confirmed' && $o->decided_by !== null,
            'unconfirm' => ($o = ChangeFacts::accepted($v, null, true)['opportunity'] ?? null) !== null && $o->status !== 'confirmed',
            default => false,
        };
    }
}
