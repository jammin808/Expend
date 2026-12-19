<?php

namespace App\Domain\Intel\Detectors;

use App\Domain\Calendar\CalendarReader;
use App\Domain\Calendar\CalendarVersions;
use App\Domain\Calendar\ChangeFacts;
use App\Domain\Calendar\EntryClient;
use App\Domain\Intel\Contracts\CoversCodes;
use App\Domain\Intel\Contracts\Detector;
use App\Domain\Intel\Coverage;
use App\Domain\Intel\Cycle\CycleContext;
use App\Domain\Intel\FindingDraft;
use App\Domain\Intel\Grades;
use App\Domain\Intel\Ref;
use App\Domain\Invoices\InvoicePayments;
use App\Domain\Jobs\CalendarMonth;
use App\Domain\Jobs\Opportunities;
use App\Domain\Jobs\PoStatus;
use App\Domain\Todo\Dismissals;
use App\Domain\Todo\TodoList;
use App\Models\CalendarAttachment;
use App\Models\CalendarEvent;
use App\Models\CalendarEventVersion;
use App\Models\CalendarJobLink;
use App\Models\CalendarSource;
use App\Models\Client;
use App\Models\Document;
use App\Models\DocumentFact;
use App\Models\Invoice;
use App\Models\JobDay;
use App\Models\JobFind;
use App\Models\TaxYear;
use App\Models\TravelItem;
use App\Models\WorkJob;
use App\Support\UkTaxYear;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * What changed in your calendar that your jobs don't show yet (Stage C: C2, C4, C5), the to-do group "From your
 * calendar". Only reads; nothing here changes a job or an entry, and nothing changes a job's days on its own: one
 * press moves only what the item shows (Calendar\ChangeActions).
 *
 *  - calendar.job_changed: an entry on a job moved to other dates (cal_moved:{version}), was cancelled or is gone from
 *    your calendar while the job is still booked (cal_gone:{version}), or you said yes in your calendar to a hold
 *    that's still pencilled in Expend (cal_accepted:{version});
 *  - calendar.po_entry: a PO with no job whose start date is a day your calendar has on one booked job
 *    (po_job:{document}:{job});
 *  - calendar.file_unshared: a file attached to a work entry that Google Drive won't let your account open
 *    (cal_file:{attachment}).
 *
 * Only date changes, cancellations and your own replies count (never a time on the same days), and only once they've
 * held across two whole checks of their calendar (CalendarVersions::settled). Never on Telegram (Intel\ToDoOnly).
 */
final class CalendarChanges implements CoversCodes, Detector
{
    public const CODE = 'calendar.changes';

    public const CODES = ['calendar.job_changed', 'calendar.po_entry', 'calendar.file_unshared'];

    public const VERSION = 1;

    public const GROUP = 'calendar';

    /** A job finished more than this many days ago is left alone. */
    public const FINISHED_DAYS = 7;

    /** "You accepted" looks at replies from the last this many days. */
    public const ACCEPTED_DAYS = 30;

    /** A PO received in the last this many days... */
    public const PO_DAYS = 120;

    /** ...whose start date is no more than this many days ago. */
    public const PO_BACK_DAYS = 30;

    /** The note "Keep" leaves. */
    public const KEPT = 'Kept the job as it is';

    private Coverage $coverage = Coverage::Failed;

    private ?int $checked = null;

    /** @var array<int, string>|null each calendar's kind by id */
    private ?array $kinds = null;

    public function code(): string
    {
        return self::CODE;
    }

    public function codes(): array
    {
        return self::CODES;
    }

    public function version(): int
    {
        return self::VERSION;
    }

    public function coverage(): Coverage
    {
        return $this->coverage;
    }

    public function coverageOf(string $code): Coverage
    {
        return $this->coverage;
    }

    public function checked(): ?int
    {
        return $this->checked;
    }

    /** @return list<FindingDraft> */
    public function detect(CycleContext $ctx): array
    {
        $this->coverage = Coverage::Failed;
        $this->checked = 0;
        $sources = CalendarSource::query()->get()->keyBy('id');
        $this->kinds = $sources->map(fn (CalendarSource $s) => $s->kind)->all();
        if ($sources->isEmpty()) {
            // No calendar read yet (a source is made on the first read): nothing to compare.
            $this->coverage = Coverage::Complete;

            return [];
        }
        $drafts = [...$this->jobChanges($sources), ...$this->accepted($sources), ...$this->poEntries(), ...$this->files()];
        $this->coverage = Coverage::Complete;

        return $drafts;
    }

    // ---------------------------------------------------------------- moved, cancelled or gone (10.2, 10.3)

    /** @return list<FindingDraft> */
    private function jobChanges($sources): array
    {
        $since = CarbonImmutable::now(CalendarEvent::TZ)->subDays(self::FINISHED_DAYS)->format('Y-m-d');
        $links = CalendarJobLink::query()->whereNotNull('work_job_id')->where('not_job', false)->get();
        if ($links->isEmpty()) {
            return [];
        }
        $jobs = WorkJob::query()->whereIn('id', $links->pluck('work_job_id')->unique())->whereIn('status', ['booked', 'done'])
            ->whereDate('ends_on', '>=', $since)->get()->keyBy('id');
        $entries = $links->countBy('work_job_id');
        $drafts = [];
        foreach ($links as $link) {
            $job = $jobs[$link->work_job_id] ?? null;
            if ($job === null) {
                continue;
            }
            $v = ChangeFacts::current($link->event_key);
            if ($v === null || ! CalendarVersions::settled($v, $sources[$v->source_id] ?? null)) {
                continue;
            }
            $this->checked++;
            if ($v->missing_since === null) {
                $moved = ChangeFacts::moved($v, $this->kinds);
                if ($moved !== null && ! self::keptBefore($v, $moved['e'])) {
                    $drafts[] = $this->movedDraft($v, $moved, (int) ($entries[$job->id] ?? 1));
                }
            } elseif ($job->status === 'booked' && ($gone = ChangeFacts::gone($v)) !== null) {
                $one = ChangeFacts::oneOfSeveral($gone['job'], $v);
                if ($one === null) {
                    $drafts[] = $this->goneDraft($v, $gone['job'], $gone['why']);
                } elseif ($one['held']->isNotEmpty() && $one['left'] !== []) {
                    $drafts[] = $this->dayGoneDraft($v, $gone['job'], $gone['why'], $one); // the job's other entries are still on
                }
            }
        }

        return $drafts;
    }

    /**
     * Keep was pressed on this same move before, read the other way: the secret address and Google's own reading tell
     * an entry's versions apart by your reply and the organiser too (only Google's gives them), so the same move read
     * the other way after a switch is another version. Asked about once, not again.
     */
    public static function keptBefore(CalendarEventVersion $v, array $days): bool
    {
        foreach (CalendarEventVersion::query()->where('event_key', $v->event_key)->where('id', '!=', $v->id)->get() as $other) {
            if (ChangeFacts::days($other) === $days && Dismissals::hiddenNow(self::movedKey($other->id)) === 'dismissed') {
                return true;
            }
        }

        return false;
    }

    public static function movedKey(int $version): string
    {
        return 'cal_moved:'.$version;
    }

    public static function goneKey(int $version): string
    {
        return 'cal_gone:'.$version;
    }

    /** The job's name in a moved item: its title when it's the job's only entry, else the entry's title with the job's. */
    public static function name(WorkJob $job, CalendarEventVersion $v, int $entries): string
    {
        return $entries <= 1 ? $job->title : '“'.$v->summary.'” ('.$job->title.')';
    }

    /**
     * Whether Move the job can be one tap: the job is booked, has no issued invoice, and none of the days it would
     * change are days you set yourself. Otherwise why not, in words.
     */
    public static function notOneTap(WorkJob $job, iterable $days): ?string
    {
        foreach ($days as $d) {
            if ($d instanceof JobDay && $d->source === 'you') {
                return 'Some of these days you set yourself, so change them on the job’s page.';
            }
        }
        if (Invoice::query()->where('work_job_id', $job->id)->whereIn('status', InvoicePayments::PAYABLE)->exists()) {
            return 'The job is invoiced, so change its days on the job’s page.';
        }
        if ($job->status !== 'booked') {
            return 'The job is marked done, so change its days on the job’s page.';
        }

        return null;
    }

    /** The first locked tax year among these dates, if any. */
    public static function lockedYear(array $dates): ?string
    {
        $locked = TaxYear::query()->whereNotNull('locked_at')->pluck('label')->all();
        foreach ($dates as $d) {
            $label = UkTaxYear::fromDate($d)->label();
            if (in_array($label, $locked, true)) {
                return $label;
            }
        }

        return null;
    }

    private function movedDraft(CalendarEventVersion $v, array $m, int $entries): FindingDraft
    {
        /** @var WorkJob $job */
        $job = $m['job'];
        $name = self::name($job, $v, $entries);
        $e = ChangeFacts::span($m['e']);
        $j = ChangeFacts::span($m['j_dates']);
        $overlap = array_intersect($m['e'], $m['j_dates']) !== [];
        $title = ($overlap ? 'Your calendar changed ' : 'Your calendar moved ').$name.' to '.$e.'; the job is '.$j;
        $why = self::notOneTap($job, $m['j']);
        $locked = self::lockedYear([...$m['e'], ...$m['j_dates']]);
        // "Move the job" is named only where that button is shown; the time carries its day unless it was today.
        $detail = 'Seen in two checks, last at '.self::lastAt($v).'.'
            .($why !== null ? ' '.$why : ' Move the job changes its days to the calendar’s.'.($locked !== null ? ' '.$locked.' is locked: only the job’s days change, nothing in your accounts.' : ''));
        $actions = $why === null
            ? [TodoList::action('cal', $v->id.':move', 'Move the job', 'primary'), TodoList::action('cal', $v->id.':keep', 'Keep', 'ghost')]
            : [TodoList::link('Change the job’s days', '/jobs/'.$job->id.'#days', 'default'), TodoList::action('cal', $v->id.':keep', 'Keep', 'ghost')];

        return $this->draft(self::movedKey($v->id), 'calendar.job_changed', 2, $title, $detail, '/jobs/'.$job->id.'#days', $actions,
            Ref::make('cal', $v->event_key, null, $v->content_sha1), [Ref::make('job', $job->id)], 'job:'.$job->id);
    }

    /** "Acme Events’" (a name ending in s), "Alex Smith’s". */
    public static function whose(string $name): string
    {
        return preg_match('/s$/iu', trim($name)) === 1 ? trim($name).'’' : trim($name).'’s';
    }

    /** When a version was last seen: "14:05" today, "17 Dec, 23:32" before (sync tokens leave it days old). */
    public static function lastAt(CalendarEventVersion $v): string
    {
        $at = $v->last_seen_at?->copy()->setTimezone(CalendarEvent::TZ);
        if ($at === null) {
            return 'the last check';
        }

        return $at->isSameDay(CarbonImmutable::now(CalendarEvent::TZ)) ? $at->format('H:i') : $at->format('j M, H:i');
    }

    /** "the hotel’s still booked", "your train is still booked", "2 bookings are still on", "the job’s still on". */
    public static function stillOn(WorkJob $job): string
    {
        $items = TravelItem::query()->where('work_job_id', $job->id)->where('status', 'booked')->get(['id', 'kind']);
        if ($items->count() > 1) {
            return $items->count().' bookings are still on';
        }
        if ($items->count() === 0) {
            return 'the job’s still on';
        }

        return match ($items->first()->kind) {
            'hotel' => 'the hotel’s still booked',
            'rail' => 'your train is still booked',
            'flight' => 'your flight is still booked',
            'car_hire' => 'your hire car is still booked',
            'coach' => 'your coach is still booked',
            'parking' => 'your parking is still booked',
            'taxi' => 'your taxi is still booked',
            default => 'a booking is still on',
        };
    }

    private function goneDraft(CalendarEventVersion $v, WorkJob $job, string $why): FindingDraft
    {
        $cancelled = $why === 'cancelled';
        $title = $job->title.($cancelled ? ': cancelled in your calendar; ' : ': gone from your calendar; ').self::stillOn($job);
        $detail = '“'.$v->summary.'” on '.ChangeFacts::span(ChangeFacts::days($v))
            .($cancelled ? ' was cancelled in your calendar (seen in two checks).' : ' isn’t in your calendar any more (checked twice).')
            .' In Expend the job is still booked.';
        $travel = TravelItem::query()->where('work_job_id', $job->id)->where('status', 'booked')->orderBy('id')->limit(5)->pluck('id')
            ->map(fn ($id) => Ref::make('travel', $id))->all();

        return $this->draft(self::goneKey($v->id), 'calendar.job_changed', 2, $title, $detail, '/jobs/'.$job->id,
            [TodoList::action('cal', $v->id.':cancel', 'Mark cancelled', 'primary'), TodoList::action('cal', $v->id.':keep', 'Keep the job', 'ghost')],
            Ref::make('cal', $v->event_key, null, $v->content_sha1), [Ref::make('job', $job->id), ...$travel], 'job:'.$job->id);
    }

    /**
     * One entry of a job over several entries was cancelled or went, and the job's other entries are still in your
     * calendar: about that entry's days only. [Take that day off the job] (with Undo) or [Keep]; never Mark cancelled.
     *
     * @param  array{held: Collection<int, JobDay>, left: list<string>}  $one
     */
    private function dayGoneDraft(CalendarEventVersion $v, WorkJob $job, string $why, array $one): FindingDraft
    {
        $dates = $one['held']->map(fn (JobDay $d) => $d->on_date->format('Y-m-d'))->all();
        $title = '“'.$v->summary.'” on '.ChangeFacts::span($dates).($why === 'cancelled' ? ' was cancelled in your calendar; ' : ' isn’t in your calendar any more; ')
            .$job->title.' still has '.ChangeFacts::span($one['left']);
        $that = count($dates) === 1 ? 'that day' : 'those days';
        $no = self::notOneTap($job, $one['held']);
        $detail = ($why === 'cancelled' ? 'Seen in two checks. ' : 'Checked twice. ').'The job’s other days are still in your calendar, so the job stays booked. '
            .($no !== null ? $no : 'Take '.$that.' off the job, or keep '.(count($dates) === 1 ? 'it' : 'them').'.');
        $actions = $no === null
            ? [TodoList::action('cal', $v->id.':dropday', 'Take '.$that.' off the job', 'primary'), TodoList::action('cal', $v->id.':keep', 'Keep', 'ghost')]
            : [TodoList::link('Change the job’s days', '/jobs/'.$job->id.'#days', 'default'), TodoList::action('cal', $v->id.':keep', 'Keep', 'ghost')];

        return $this->draft(self::goneKey($v->id), 'calendar.job_changed', 2, $title, $detail, '/jobs/'.$job->id.'#days', $actions,
            Ref::make('cal', $v->event_key, null, $v->content_sha1), [Ref::make('job', $job->id)], 'job:'.$job->id);
    }

    // ---------------------------------------------------------------- you accepted a hold (10.4)

    /** @return list<FindingDraft> */
    private function accepted($sources): array
    {
        $drafts = [];
        $versions = CalendarEventVersion::query()->where('my_response', 'accepted')->whereNull('superseded_at')->whereNull('missing_since')
            ->where('current_since', '>=', CarbonImmutable::now()->subDays(self::ACCEPTED_DAYS))->orderBy('id')->get();
        foreach ($versions as $v) {
            if (! CalendarVersions::settled($v, $sources[$v->source_id] ?? null)) {
                continue;
            }
            $this->checked++;
            $found = ChangeFacts::accepted($v, $this->kinds);
            if ($found === null) {
                continue;
            }
            $o = $found['opportunity'];
            $client = $o->client?->name ?? ($o->client_name ?: null);
            $dates = ChangeFacts::span(ChangeFacts::days($v));
            $what = $o->status === 'enquiry' ? 'invitation' : 'hold';
            $title = $client !== null ? 'You accepted '.self::whose($client).' '.$what.' for '.$dates : 'You accepted the '.$what.' “'.$v->summary.'” for '.$dates;
            $drafts[] = $this->draft('cal_accepted:'.$v->id, 'calendar.job_changed', 3, $title,
                'In your calendar you said yes to “'.$v->summary.'”. In Expend it’s still pencilled.', '/opportunities/'.$o->id,
                [TodoList::action('cal', $v->id.':confirm', 'Mark confirmed', 'primary')],
                Ref::make('cal', $v->event_key, null, $v->content_sha1), array_values(array_filter([$found['job'] ? Ref::make('job', $found['job']->id) : null])),
                $found['job'] ? 'job:'.$found['job']->id : null);
        }

        return $drafts;
    }

    // ---------------------------------------------------------------- a PO and an entry on the same day (10.5)

    /** @return list<FindingDraft> */
    private function poEntries(): array
    {
        if (CalendarReader::mode() !== 'api') {
            return []; // only once Google reads your calendar: until Reconnect, the to-do list stays as it was (deploy day quiet)
        }
        $docs = Document::query()->whereNull('work_job_id')->where('status', '!=', 'held')->where('received_at', '>=', CarbonImmutable::now()->subDays(self::PO_DAYS))
            ->get()->filter(fn (Document $d) => PoStatus::isPo($d))->keyBy('id');
        if ($docs->isEmpty()) {
            return [];
        }
        $from = CarbonImmutable::now(CalendarEvent::TZ)->subDays(self::PO_BACK_DAYS)->format('Y-m-d');
        $facts = DocumentFact::query()->whereIn('document_id', $docs->keys())->where('field', 'start_date')->whereNotNull('on_date')->whereDate('on_date', '>=', $from)
            ->orderBy('id')->get()->unique('document_id');
        $drafts = [];
        foreach ($facts as $fact) {
            $doc = $docs[$fact->document_id];
            $date = $fact->on_date->format('Y-m-d');
            $this->checked++;
            $found = self::poMatch($doc, $date);
            if ($found === null) {
                continue;
            }
            ['job' => $job, 'version' => $v] = $found;
            $po = trim((string) ($doc->extraction['po']['po_number'] ?? ''));
            $sender = self::poFrom($doc);
            $drafts[] = $this->draft('po_job:'.$doc->id.':'.$job->id, 'calendar.po_entry', 3,
                'A PO for '.CarbonImmutable::parse($date)->format('j M').' arrived; your calendar has “'.$v->summary.'” that day',
                ($po !== '' ? 'PO '.$po.' from ' : 'A PO from ').$sender.' · “'.$v->summary.'” '
                    // The entry named like its job: "is a booked job", not "is on New Year party".
                    .(mb_strtolower(trim((string) $v->summary)) === mb_strtolower(trim((string) $job->title)) ? 'is a booked job' : 'is on '.$job->title).'. Link the PO to it?',
                '/documents/'.$doc->id,
                [TodoList::action('calpo', $doc->id.':'.$v->id.':link', 'Link them', 'primary'), TodoList::action('calpo', $doc->id.':'.$v->id.':no', 'Not this', 'ghost')],
                Ref::make('doc', $doc->id), [Ref::make('cal', $v->event_key, null, $v->content_sha1), Ref::make('job', $job->id)], 'job:'.$job->id);
        }

        return $drafts;
    }

    /**
     * The one booked job a PO's start date is on in your calendar, with the entry's current version: entries covering
     * that day (not ones Google copied from an email), on a booked job; exactly one such job, not one you said the PO
     * isn't for, and no possible link of the two already waiting on the job's page. Null otherwise.
     *
     * @return array{job: WorkJob, version: CalendarEventVersion, entry: CalendarEvent}|null
     */
    public static function poMatch(Document $doc, string $date): ?array
    {
        if ($doc->work_job_id !== null) {
            return null;
        }
        $hits = [];
        foreach (CalendarMonth::covering($date, $date) as $entry) {
            if ($entry->isFromGmail()) {
                continue;
            }
            $key = $entry->event_key ?? $entry->key();
            $link = ChangeFacts::link($key);
            if ($link === null || isset($hits[$link->work_job_id])) {
                continue;
            }
            $hits[$link->work_job_id] = $entry;
        }
        $jobs = WorkJob::query()->whereIn('id', array_keys($hits))->where('status', 'booked')->get();
        if ($jobs->count() !== 1) {
            return null;
        }
        $job = $jobs->first();
        if (in_array($job->id, $doc->job_rejected ?? [], true)
            || JobFind::query()->where('work_job_id', $job->id)->where('type', 'document')->where('ref', (string) $doc->id)->where('status', 'possible')->exists()) {
            return null;
        }
        $entry = $hits[$job->id];
        $v = ChangeFacts::current($entry->event_key ?? $entry->key());

        return $v !== null && $v->missing_since === null ? ['job' => $job, 'version' => $v, 'entry' => $entry] : null;
    }

    /** Who a PO is from: the client it bills, else the sender's name (never an address). */
    private static function poFrom(Document $doc): string
    {
        $name = trim((string) ($doc->extraction['po']['bill_to_name'] ?? ''));
        if ($name !== '') {
            return $name;
        }
        $top = $doc->parent_id ? ($doc->parent ?? $doc) : $doc;
        $sender = Opportunities::senderOf($top)['name'] ?? null;

        return is_string($sender) && $sender !== '' && ! str_contains($sender, '@') ? $sender : 'the sender';
    }

    // ---------------------------------------------------------------- a file that isn't shared (10.6)

    /** @return list<FindingDraft> */
    private function files(): array
    {
        $files = CalendarAttachment::query()->where('status', 'not_shared')->whereNull('gone_at')->orderBy('id')->get();
        if ($files->isEmpty()) {
            return [];
        }
        $clients = new EntryClient(Client::query()->pluck('name', 'id')->all());
        $drafts = [];
        foreach ($files as $file) {
            $this->checked++;
            $entry = CalendarEvent::query()->where('event_key', $file->event_key)->first();
            if ($entry === null || ! ChangeFacts::inWindow($entry) || ! ChangeFacts::isWork($entry)) {
                continue;
            }
            $name = ChangeFacts::title($file);
            $client = $clients->for($entry);
            $title = $client !== null
                ? $client.'’s “'.$name.'” isn’t shared with you: ask them to forward it'
                : '“'.$name.'” on “'.$entry->summary.'” isn’t shared with you: ask whoever sent it to forward it';
            $actions = [TodoList::action('calfile', $file->id.':retry', 'Try again', 'primary'), TodoList::action('calfile', $file->id.':skip', 'Not needed', 'ghost')];
            if (is_string($file->file_url) && str_starts_with($file->file_url, 'https://')) {
                $actions[] = TodoList::link('Open in Drive', $file->file_url);
            }
            $drafts[] = $this->draft('cal_file:'.$file->id, 'calendar.file_unshared', 4, $title,
                'It’s attached to “'.$entry->summary.'” on '.CarbonImmutable::parse($entry->day())->format('D j M').' in your calendar, but Google Drive won’t let your account open it. '
                .'When they’ve shared it, press Try again; if they email it, it’ll arrive by itself.',
                '/jobs/calendar?'.http_build_query(['entry' => $file->event_key, 'm' => substr($entry->day(), 0, 7)]), $actions,
                Ref::make('cal', $file->event_key), [], null);
        }

        return $drafts;
    }

    /**
     * @param  list<array>  $actions
     * @param  list<string>  $evidence
     */
    private function draft(string $key, string $code, int $priority, string $title, string $detail, string $href, array $actions, string $subject, array $evidence, ?string $scope): FindingDraft
    {
        return new FindingDraft(key: $key, code: $code, group: self::GROUP, priority: $priority, title: $title, detail: $detail, href: $href,
            subjectRef: $subject, scopeRef: $scope, evidence: $evidence, direction: 'none', grade: Grades::forCode($code)[0], actions: $actions,
            detectorVersion: self::VERSION);
    }
}
