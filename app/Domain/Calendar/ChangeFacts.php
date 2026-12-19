<?php

namespace App\Domain\Calendar;

use App\Domain\Clients\ClientDomains;
use App\Domain\Jobs\JobDays;
use App\Domain\Jobs\JobFinder;
use App\Models\CalendarAttachment;
use App\Models\CalendarEvent;
use App\Models\CalendarEventVersion;
use App\Models\CalendarJobLink;
use App\Models\CalendarSource;
use App\Models\JobCandidate;
use App\Models\JobDay;
use App\Models\Opportunity;
use App\Models\WorkJob;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * What a change in your calendar means for a job (Stage C, C4): the facts the to-do items in "From your calendar" are
 * worked out from (Intel\Detectors\CalendarChanges), worked out again when you press one of their buttons
 * (Calendar\ChangeActions), so a press acts on exactly what the item showed. Only reads.
 *
 * Only date changes, cancellations and your own replies count: a change of time on the same days is left alone, and
 * so is a version that came from switching between the secret address and Google's own reading (a version is only
 * ever compared with versions read the same way).
 */
final class ChangeFacts
{
    /** The hold statuses a "you accepted" item is about: not confirmed yet. */
    public const HOLDS = ['enquiry', 'held', 'offered'];

    /** The most days an entry is taken to cover (as JobDays::fromCalendar). */
    private const MAX_DAYS = 31;

    /** The entry a version describes, as a calendar row (not saved), for its UK days and times. */
    public static function entry(CalendarEventVersion $v): CalendarEvent
    {
        return (new CalendarEvent)->forceFill([
            'event_key' => $v->event_key, 'uid' => $v->uid, 'summary' => $v->summary, 'location' => $v->location, 'all_day' => $v->all_day,
            'starts_at' => $v->getRawOriginal('starts_at'), 'ends_at' => $v->getRawOriginal('ends_at'), 'organiser_domain' => $v->organiser_domain,
        ]);
    }

    /** @return list<string> the UK dates a version's entry covers (its first day to JobDays::lastDay), oldest first */
    public static function days(CalendarEventVersion $v): array
    {
        $event = self::entry($v);
        $out = [];
        $last = JobDays::lastDay($event);
        for ($d = CarbonImmutable::parse($event->day()), $i = 0; $d->format('Y-m-d') <= $last && $i < self::MAX_DAYS; $d = $d->addDay(), $i++) {
            $out[] = $d->format('Y-m-d');
        }

        return $out;
    }

    /** "3 Dec", "3–4 Dec", "30 Nov–2 Dec": a run of dates as the to-do list says them (first to last). */
    public static function span(array $dates): string
    {
        $dates = array_values($dates);
        sort($dates);
        if ($dates === []) {
            return '';
        }
        $a = CarbonImmutable::parse($dates[0]);
        $b = CarbonImmutable::parse(end($dates));
        if ($a->isSameDay($b)) {
            return $a->format('j M');
        }

        return ($a->isSameMonth($b) ? $a->format('j') : $a->format('j M')).'–'.$b->format('j M');
    }

    /** The key's current version (the newest one not superseded), if any. */
    public static function current(string $key): ?CalendarEventVersion
    {
        return CalendarEventVersion::query()->where('event_key', $key)->whereNull('superseded_at')->orderByDesc('id')->first();
    }

    /** The calendar's link to a job for this entry, when it puts the entry on a job. */
    public static function link(string $key): ?CalendarJobLink
    {
        $link = CalendarJobLink::query()->where('event_key', $key)->first();

        return $link?->onJob() ? $link : null;
    }

    /**
     * An entry on a job whose dates moved (10.2): its job, the entry's days now (E), the job's days the entry held (J:
     * the days named after the entry, else the job's days within the entry's earlier dates), and the earlier version
     * whose dates differ (P). Null when the version isn't current, the entry isn't on a job, its dates never changed
     * (as read the same way), or the job's days already match.
     *
     * @param  array<int, string>|null  $kinds  each calendar's kind (api, ics) by id, read when not given
     * @return array{link: CalendarJobLink, job: WorkJob, e: list<string>, j: Collection<int, JobDay>, j_dates: list<string>, p: CalendarEventVersion}|null
     */
    public static function moved(CalendarEventVersion $v, ?array $kinds = null): ?array
    {
        if ($v->superseded_at !== null || $v->missing_since !== null) {
            return null;
        }
        $link = self::link($v->event_key);
        $job = $link ? WorkJob::query()->with('days')->find($link->work_job_id) : null;
        if ($job === null) {
            return null;
        }
        $e = self::days($v);
        $kinds ??= CalendarSource::query()->pluck('kind', 'id')->all();
        $kindOf = fn (CalendarEventVersion $x) => $x->source_id !== null ? ($kinds[$x->source_id] ?? null) : null;
        $p = CalendarEventVersion::query()->where('event_key', $v->event_key)->whereNotNull('superseded_at')->where('id', '!=', $v->id)
            ->orderByDesc('superseded_at')->orderByDesc('id')->get()
            ->first(fn (CalendarEventVersion $x) => $kindOf($x) === $kindOf($v) && self::days($x) !== $e);
        if ($p === null) {
            return null;
        }
        $tied = $job->days->filter(fn (JobDay $d) => $d->calendar_key === $v->event_key)->values();
        $before = self::days($p);
        $j = $tied->isNotEmpty() ? $tied : $job->days->filter(fn (JobDay $d) => in_array($d->on_date->format('Y-m-d'), $before, true))->values();
        $dates = $j->map(fn (JobDay $d) => $d->on_date->format('Y-m-d'))->sort()->values()->all();
        if ($dates === [] || $dates === $e) {
            return null;
        }

        return ['link' => $link, 'job' => $job, 'e' => $e, 'j' => $j, 'j_dates' => $dates, 'p' => $p];
    }

    /**
     * An entry on a job that's gone from your calendar or was cancelled there (10.3): its last version, missing as
     * gone or cancelled (never because its calendar was unticked, the switch from the feed, or the window read), with
     * no row left in the calendar. Null otherwise.
     *
     * @return array{link: CalendarJobLink, job: WorkJob, why: string}|null
     */
    public static function gone(CalendarEventVersion $v): ?array
    {
        if ($v->superseded_at !== null || $v->missing_since === null || ! in_array($v->missing_why, ['cancelled', 'gone'], true)) {
            return null;
        }
        if (CalendarEvent::query()->where('event_key', $v->event_key)->exists()) {
            return null;
        }
        $link = self::link($v->event_key);
        $job = $link ? WorkJob::query()->find($link->work_job_id) : null;

        return $job ? ['link' => $link, 'job' => $job, 'why' => (string) $v->missing_why] : null;
    }

    /**
     * One entry of a job over several entries went (10.3): another of the job's entries is still in your calendar, so
     * the item is about that entry's days only, never the whole job. Its days on the job (held: the days named after
     * the entry, else the job's days within its dates) and the job's other days (left). Null when no other entry of
     * the job is in your calendar.
     *
     * @return array{held: Collection<int, JobDay>, left: list<string>}|null
     */
    public static function oneOfSeveral(WorkJob $job, CalendarEventVersion $v): ?array
    {
        $others = CalendarJobLink::query()->where('work_job_id', $job->id)->where('event_key', '!=', $v->event_key)->where('not_job', false)->pluck('event_key')->all();
        if ($others === [] || ! CalendarEvent::query()->whereIn('event_key', $others)->exists()) {
            return null;
        }
        $days = JobDay::query()->where('work_job_id', $job->id)->orderBy('on_date')->get();
        $held = $days->filter(fn (JobDay $d) => $d->calendar_key === $v->event_key)->values();
        if ($held->isEmpty()) {
            $dates = self::days($v);
            $held = $days->filter(fn (JobDay $d) => $d->calendar_key === null && in_array($d->on_date->format('Y-m-d'), $dates, true))->values();
        }
        $ids = $held->pluck('id')->all();
        $left = $days->reject(fn (JobDay $d) => in_array($d->id, $ids, true))->map(fn (JobDay $d) => $d->on_date->format('Y-m-d'))->values()->all();

        return ['held' => $held, 'left' => $left];
    }

    /**
     * You said yes in your calendar to someone else's entry (10.4): its version is your acceptance, the version before
     * it (read the same way) was a "maybe" or no answer, and an opportunity is still a hold for it: the job's one not
     * yet decided, or, for an entry not on a job, the one open hold on those dates from the organiser's client.
     *
     * With $confirmedToo (after Mark confirmed, for its Undo and fingerprint), the opportunity it was about is found
     * once confirmed as well.
     *
     * @param  array<int, string>|null  $kinds
     * @return array{opportunity: Opportunity, job: ?WorkJob, previous: CalendarEventVersion}|null
     */
    public static function accepted(CalendarEventVersion $v, ?array $kinds = null, bool $confirmedToo = false): ?array
    {
        if ($v->superseded_at !== null || $v->missing_since !== null || $v->my_response !== 'accepted') {
            return null;
        }
        $row = CalendarEvent::query()->where('event_key', $v->event_key)->first();
        if ($row === null || $row->organiser_self === true) {
            return null;
        }
        $kinds ??= CalendarSource::query()->pluck('kind', 'id')->all();
        $kindOf = fn (CalendarEventVersion $x) => $x->source_id !== null ? ($kinds[$x->source_id] ?? null) : null;
        $previous = CalendarEventVersion::query()->where('event_key', $v->event_key)->whereNotNull('superseded_at')->where('id', '!=', $v->id)
            ->orderByDesc('superseded_at')->orderByDesc('id')->first();
        if ($previous === null || $kindOf($previous) !== $kindOf($v) || ! in_array($previous->my_response, ['needsAction', 'tentative'], true)) {
            return null;
        }
        $statuses = $confirmedToo ? [...self::HOLDS, 'confirmed'] : self::HOLDS;
        $link = self::link($v->event_key);
        if ($link !== null) {
            $o = Opportunity::query()->where('work_job_id', $link->work_job_id)->whereIn('status', $statuses)
                ->when(! $confirmedToo, fn ($q) => $q->whereNull('decided_by'))->orderByDesc('id')->first();

            return $o ? ['opportunity' => $o, 'job' => WorkJob::query()->find($link->work_job_id), 'previous' => $previous] : null;
        }
        $domain = mb_strtolower((string) $v->organiser_domain);
        if ($domain === '') {
            return null;
        }
        $client = ClientDomains::clientFor($domain);
        $days = self::days($v);
        $found = Opportunity::query()->whereNull('work_job_id')->whereIn('status', $statuses)->get()
            ->filter(fn (Opportunity $o) => array_intersect($o->dayDates(), $days) !== []
                && (($client !== null && (int) $o->client_id === $client) || ClientDomains::domainOf($o->contact_email) === $domain))
            ->values();

        return $found->count() === 1 ? ['opportunity' => $found->first(), 'job' => null, 'previous' => $previous] : null;
    }

    /**
     * Whether an entry is work, so its files may be fetched from Drive (section 7): it's on a job, it's an open possible
     * job, or its organiser or a guest is from a known client's domain. Its day must also be from 30 days back to 120
     * ahead (checked by the caller with inWindow()).
     */
    public static function isWork(CalendarEvent $event): bool
    {
        if (self::link($event->event_key ?? $event->key()) !== null) {
            return true;
        }
        if (JobCandidate::query()->where('status', 'open')->get(['id', 'sources'])->contains(fn (JobCandidate $c) => self::fromEntry($c, $event))) {
            return true;
        }

        return (new EntryClient([]))->fromDomains($event) !== null;
    }

    /** Whether an entry's day is within the window files are fetched for: 30 days back to 120 ahead. */
    public static function inWindow(CalendarEvent $event): bool
    {
        $today = CarbonImmutable::now(CalendarEvent::TZ)->format('Y-m-d');
        $day = $event->day();

        return $day >= CarbonImmutable::parse($today)->subDays(30)->format('Y-m-d') && JobDays::lastDay($event) >= CarbonImmutable::parse($today)->subDays(30)->format('Y-m-d')
            && $day <= CarbonImmutable::parse($today)->addDays(120)->format('Y-m-d');
    }

    /** Whether a possible job was found from this entry. */
    private static function fromEntry(JobCandidate $candidate, CalendarEvent $event): bool
    {
        $key = $event->event_key ?? $event->key();
        foreach ((array) $candidate->sources as $s) {
            if (($s['type'] ?? null) === 'calendar' && ($s['id'] ?? null) === $key) {
                return true;
            }
        }

        return false;
    }

    /** An attachment's title without its extension ("Call sheet v3" for "Call sheet v3.pdf"). */
    public static function title(CalendarAttachment $file): string
    {
        $name = trim((string) $file->title);
        $bare = preg_replace('/\.[A-Za-z0-9]{1,5}$/', '', $name);

        return $bare !== null && $bare !== '' ? $bare : $name;
    }

    /** The entry an attachment is on, as your calendar has it now. */
    public static function entryOf(CalendarAttachment $file): ?CalendarEvent
    {
        return JobFinder::event($file->event_key, null);
    }
}
