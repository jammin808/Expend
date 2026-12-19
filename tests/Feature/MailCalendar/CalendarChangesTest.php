<?php

namespace Tests\Feature\MailCalendar;

use App\Domain\Calendar\CalendarReader;
use App\Domain\Calendar\ChangeFacts;
use App\Domain\Gmail\GmailClient;
use App\Domain\Intel\Cycle\CycleContext;
use App\Domain\Intel\Cycle\CycleRunner;
use App\Domain\Intel\Cycle\MorningReport;
use App\Domain\Intel\Cycle\Steps\RecommendAlerts;
use App\Domain\Jobs\JobFinder;
use App\Domain\Telegram\Telegram;
use App\Domain\Todo\FindingsRegistry;
use App\Domain\Todo\TodoList;
use App\Models\Allocation;
use App\Models\AuditEvent;
use App\Models\CalendarEvent;
use App\Models\CalendarEventVersion;
use App\Models\CalendarJobLink;
use App\Models\CalendarSource;
use App\Models\Document;
use App\Models\DocumentFact;
use App\Models\Invoice;
use App\Models\JobDay;
use App\Models\JobFind;
use App\Models\Opportunity;
use App\Models\Setting;
use App\Models\TaxYear;
use App\Models\TravelItem;
use App\Models\User;
use App\Models\WorkJob;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Stage C, C4 and C5 (design tests 38-49): what changed in your calendar that your jobs don't show yet, on the to-do
 * list under "From your calendar". An entry on a job moved, was cancelled or is gone; you said yes to a hold; a PO's
 * date is a day your calendar has on one job. Only once a change has held across two checks; one press does only what
 * the item showed (with Undo); never on Telegram.
 */
class CalendarChangesTest extends TestCase
{
    use RefreshDatabase;

    private const ME = FakeCalendar::ACCOUNT;

    private const ORGANISER = 'jo@acme-events.example.test';

    private const FEED = 'https://calendar.example.test/private/basic.ics';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Sleep::fake();
        Queue::fake();
        Carbon::setTestNow(CarbonImmutable::parse('2026-11-24 10:00:00'));
        Setting::put('job_finder_auto', false);
        $this->actingAs(User::factory()->create(['name' => 'Alex Smith', 'email' => 'alex@example.test']));
    }

    private function later(int $minutes = 15): void
    {
        Carbon::setTestNow(Carbon::now()->addMinutes($minutes));
    }

    /** One check of the calendar, then the clock moves on. */
    private function read(): array
    {
        $result = (new CalendarReader)->run('schedule', CalendarReader::BUDGET);
        $this->assertTrue($result['ok'], $result['message']);
        $this->later();

        return $result;
    }

    /** A booked job made from this entry, its days named after it (as "It's a job" does). */
    private function onJob(string $key, string $title, array $dates, array $extra = []): WorkJob
    {
        $job = WorkJob::query()->create($extra + ['title' => $title, 'starts_on' => $dates[0], 'ends_on' => end($dates), 'status' => 'booked']);
        JobDay::query()->where('work_job_id', $job->id)->delete(); // the days made with the job: named after the entry instead
        foreach ($dates as $date) {
            JobDay::query()->create(['work_job_id' => $job->id, 'on_date' => $date, 'kind' => 'work', 'source' => 'calendar', 'calendar_key' => $key]);
        }
        $row = CalendarEvent::query()->where('event_key', $key)->first();
        CalendarJobLink::query()->create(['event_key' => $key, 'event_uid' => $row?->uid ?? 'uid', 'event_starts_at' => $row?->getRawOriginal('starts_at') ?? $dates[0].' 00:00:00',
            'summary' => $row?->summary ?? $title, 'work_job_id' => $job->id, 'linked_by' => 'you']);

        return $job;
    }

    private function key(array $event): string
    {
        return CalendarEvent::keyFor($event['iCalUID'], null);
    }

    private function props(string $uri = '/todo'): array
    {
        TodoList::forget();

        return json_decode(json_encode($this->get($uri)->assertOk()->viewData('page')['props']), true);
    }

    private function item(string $key, bool $must = true): ?array
    {
        $props = $this->props();
        $item = collect([...$props['items'], ...$props['below']])->firstWhere('key', $key);
        if ($must) {
            $this->assertNotNull($item, "no to-do item {$key}");
        }

        return $item;
    }

    /** The calendar's items on the list now. */
    private function calendarItems(): array
    {
        $props = $this->props();

        return array_values(array_filter([...$props['items'], ...$props['below']], fn (array $i) => $i['group'] === 'calendar'));
    }

    private function fp(array $item, string $code, string $id): string
    {
        return collect($item['actions'])->first(fn ($a) => ($a['code'] ?? null) === $code && ($a['id'] ?? null) === $id)['fp'];
    }

    private function press(string $code, string $id, ?string $fp): TestResponse
    {
        return $this->from('/todo')->call('POST', "/todo/{$code}/{$id}", [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'text/html, application/xhtml+xml', 'HTTP_X_INERTIA' => 'true', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
        ], json_encode(['fp' => $fp]));
    }

    private function days(WorkJob $job): array
    {
        return JobDay::query()->where('work_job_id', $job->id)->orderBy('on_date')->get()->map(fn (JobDay $d) => $d->on_date->format('Y-m-d'))->all();
    }

    /** "Acme Awards" on 3-4 Dec on a booked job, then moved in your calendar to $first-$last and read once. */
    private function movedOnce(FakeCalendar $g, string $first = '2026-12-05', string $last = '2026-12-06', array $job = []): array
    {
        $e = $g->allDay(self::ME, 'Acme Awards', '2026-12-03', '2026-12-04');
        $this->read();
        $work = $this->onJob($this->key($e), 'Acme Awards', ['2026-12-03', '2026-12-04'], $job);
        $g->change(self::ME, $e['id'], ['start' => ['date' => $first], 'end' => ['date' => CarbonImmutable::parse($last)->addDay()->format('Y-m-d')]]);
        $this->read();

        return [$e, $work, ChangeFacts::current($this->key($e))];
    }

    // 38
    public function test_38_a_move_shows_after_two_checks_and_move_the_job_changes_its_days_with_undo(): void
    {
        $g = FakeCalendar::install();
        [$e, $job, $v] = $this->movedOnce($g);
        $this->assertSame(['2026-12-05', '2026-12-06'], ChangeFacts::days($v));
        $this->assertSame([], $this->calendarItems(), 'One check: not yet');

        $this->read();
        $item = $this->item('cal_moved:'.$v->id);
        $this->assertSame('Your calendar moved Acme Awards to 5–6 Dec; the job is 3–4 Dec', $item['title']);
        $this->assertMatchesRegularExpression('/^Seen in two checks, last at \d\d:\d\d\. Move the job changes its days to the calendar’s\.$/u', $item['detail']);
        $this->assertSame('Seen in two checks, last at '.$v->fresh()->last_seen_at->setTimezone('Europe/London')->format('H:i').'. Move the job changes its days to the calendar’s.',
            $item['detail']);
        $this->assertSame('calendar', $item['group']);
        $this->assertSame('calendar.job_changed', $item['code']);
        $this->assertSame('/jobs/'.$job->id.'#days', $item['href']);
        $this->assertSame(['Move the job', 'Keep'], array_column($item['actions'], 'label'));
        $this->assertSame('From your calendar', TodoList::GROUPS['calendar']);

        $before = AuditEvent::query()->where('action', 'job.days_changed')->count();
        $this->press('cal', $v->id.':move', $this->fp($item, 'cal', $v->id.':move'))->assertSessionHas('success', 'Moved: Acme Awards is now 5–6 Dec.');
        $this->assertSame(['2026-12-05', '2026-12-06'], $this->days($job));
        $this->assertSame(['2026-12-05', '2026-12-06'], [$job->fresh()->starts_on->format('Y-m-d'), $job->fresh()->ends_on->format('Y-m-d')]);
        $this->assertSame($before + 1, AuditEvent::query()->where('action', 'job.days_changed')->count(), 'One history entry');
        $audit = AuditEvent::query()->where('action', 'job.days_changed')->latest('id')->first();
        $this->assertSame('You pressed Move the job: “Acme Awards” moved in your calendar', $audit->reason);
        $this->assertSame(['2026-12-03', '2026-12-04'], array_column($audit->after['moved_from'], 'date'));
        $this->assertSame($this->key($e), JobDay::query()->where('work_job_id', $job->id)->value('calendar_key'));
        $props = $this->props();
        $this->assertNull(collect($props['items'])->firstWhere('key', 'cal_moved:'.$v->id), 'Dealt with');
        $this->assertSame('Open the job', $props['flash']['follow_up'][1]['label']);

        // Undo: the days come back.
        $undo = $props['flash']['undo'];
        $this->assertSame(['cal', $v->id.':unmove'], [$undo['code'], $undo['id']]);
        $this->press('cal', $v->id.':unmove', $undo['fp'])->assertSessionHas('success', 'Undone: Acme Awards is on 3–4 Dec again.');
        $this->assertSame(['2026-12-03', '2026-12-04'], $this->days($job));
        $this->assertSame(['2026-12-03', '2026-12-04'], [$job->fresh()->starts_on->format('Y-m-d'), $job->fresh()->ends_on->format('Y-m-d')]);
        $this->assertNotNull($this->item('cal_moved:'.$v->id, false), 'Back on the list: the calendar still differs');
    }

    // 38: a press on what's already been dealt with says so
    public function test_38_move_pressed_twice_says_its_dealt_with(): void
    {
        $g = FakeCalendar::install();
        [, $job, $v] = $this->movedOnce($g);
        $this->read();
        $item = $this->item('cal_moved:'.$v->id);
        $fp = $this->fp($item, 'cal', $v->id.':move');
        $this->press('cal', $v->id.':move', $fp)->assertSessionHas('success');
        $this->press('cal', $v->id.':move', $fp)->assertSessionHas('error', 'That’s already been dealt with.');
        $this->assertSame(1, AuditEvent::query()->where('action', 'job.days_changed')->where('subject_id', $job->id)->count());
    }

    // 39
    public function test_39_a_day_you_set_yourself_gets_a_link_to_the_jobs_days_not_a_move(): void
    {
        $g = FakeCalendar::install();
        [, $job, $v] = $this->movedOnce($g);
        JobDay::query()->where('work_job_id', $job->id)->whereDate('on_date', '2026-12-04')->update(['source' => 'you']);
        $this->read();

        $item = $this->item('cal_moved:'.$v->id);
        $this->assertSame(['Change the job’s days', 'Keep'], array_column($item['actions'], 'label'));
        $this->assertSame('/jobs/'.$job->id.'#days', collect($item['actions'])->firstWhere('label', 'Change the job’s days')['href']);
        $this->assertStringEndsWith('Some of these days you set yourself, so change them on the job’s page.', $item['detail']);
        // Pressed anyway (an old page): refused in words, nothing moves.
        $this->press('cal', $v->id.':move', null)->assertSessionHas('error');
        $this->assertSame(['2026-12-03', '2026-12-04'], $this->days($job));
    }

    // 40
    public function test_40_an_invoiced_or_done_job_gets_no_move_button_and_says_why(): void
    {
        $g = FakeCalendar::install();
        [, $job, $v] = $this->movedOnce($g);
        Invoice::query()->create(['status' => 'issued', 'number' => 'INV-0042', 'work_job_id' => $job->id, 'currency' => 'GBP', 'total_minor' => 65000,
            'bill_to_name' => 'Acme Events', 'issue_date' => '2026-11-20', 'due_date' => '2026-12-20']);
        $this->read();
        $item = $this->item('cal_moved:'.$v->id);
        $this->assertSame(['Change the job’s days', 'Keep'], array_column($item['actions'], 'label'));
        $this->assertStringEndsWith('The job is invoiced, so change its days on the job’s page.', $item['detail']);
        $this->assertStringNotContainsString('Move the job', $item['detail'], 'No Move the job button, so the words don’t name it');

        Invoice::query()->delete();
        $job->update(['status' => 'done']);
        $item = $this->item('cal_moved:'.$v->id);
        $this->assertSame(['Change the job’s days', 'Keep'], array_column($item['actions'], 'label'));
        $this->assertStringEndsWith('The job is marked done, so change its days on the job’s page.', $item['detail']);
        $this->assertStringNotContainsString('Move the job', $item['detail']);

        // Seen last on an earlier day (a sync token leaves it as it was): the time carries its day.
        $seen = $v->fresh()->last_seen_at->setTimezone('Europe/London');
        Carbon::setTestNow(Carbon::now()->addDay());
        $this->assertStringStartsWith('Seen in two checks, last at '.$seen->format('j M, H:i').'.', $this->item('cal_moved:'.$v->id)['detail']);
    }

    // 41
    public function test_41_moved_and_back_before_the_second_check_shows_nothing(): void
    {
        $g = FakeCalendar::install();
        [$e] = $this->movedOnce($g);
        $g->change(self::ME, $e['id'], ['start' => ['date' => '2026-12-03'], 'end' => ['date' => '2026-12-05']]);
        $this->read();
        $this->read();

        $this->assertSame(2, CalendarEventVersion::query()->where('event_key', $this->key($e))->count(), 'The first version is current again');
        $this->assertSame([], $this->calendarItems());
    }

    // A full read over two runs counts as one check, from when it began: a move seen on its first page (and moved back
    // before the second run) isn't shown, and the next check sees it back.
    public function test_41_a_move_seen_once_in_a_full_read_over_two_runs_isnt_shown(): void
    {
        $g = FakeCalendar::install();
        $e = $g->allDay(self::ME, 'Acme Awards', '2026-12-03', '2026-12-04');
        $g->allDay(self::ME, 'Acme Expo build', '2026-12-10');
        $g->allDay(self::ME, 'Acme Gala', '2026-12-12');
        $this->read();
        $this->onJob($this->key($e), 'Acme Awards', ['2026-12-03', '2026-12-04']);

        $g->change(self::ME, $e['id'], ['start' => ['date' => '2026-12-05'], 'end' => ['date' => '2026-12-07']]);
        $g->expireTokens();
        $g->pageSize = 1;
        $g->before = function ($request, $path) {
            if (preg_match('#^calendars/[^/]+/events$#', $path)) {
                Carbon::setTestNow(Carbon::now()->addSeconds(30)); // slow answers: the run's time runs out
            }
        };
        (new CalendarReader)->run('schedule', CalendarReader::BUDGET); // the 410, then page 1 (the move), then out of time
        $this->later();
        $source = CalendarSource::query()->where('is_primary', true)->sole();
        $this->assertNotNull($source->full_page_token, 'The full read goes on next run');
        $this->assertSame('2026-12-05', substr((string) CalendarEvent::query()->where('event_key', $this->key($e))->value('starts_at'), 0, 10));

        $g->change(self::ME, $e['id'], ['start' => ['date' => '2026-12-03'], 'end' => ['date' => '2026-12-05']]); // moved back
        (new CalendarReader)->run('schedule', CalendarReader::BUDGET); // pages 2 and 3: done
        $this->later(5);
        $source->refresh();
        $this->assertNotNull($source->sync_token);
        $this->assertTrue($source->last_ok_at->lte($source->last_full_at), 'Counted from when the full read began');
        $this->assertSame([], $this->calendarItems(), 'Seen once: no item');

        $g->before = null;
        $this->read(); // the next check sees it back
        $this->read();
        $this->assertSame([], $this->calendarItems());
    }

    // Only dates count: a new time on the same days is left alone.
    public function test_41_a_time_change_on_the_same_days_shows_nothing(): void
    {
        $g = FakeCalendar::install();
        $e = $g->timed(self::ME, 'Acme Awards rig', '2026-12-03 08:00', '2026-12-03 18:00');
        $this->read();
        $this->onJob($this->key($e), 'Acme Awards', ['2026-12-03']);
        $g->change(self::ME, $e['id'], ['start' => ['dateTime' => '2026-12-03T06:00:00Z'], 'end' => ['dateTime' => '2026-12-03T20:00:00Z']]);
        $this->read();
        $this->read();

        $this->assertSame(2, CalendarEventVersion::query()->where('event_key', $this->key($e))->count());
        $this->assertSame([], $this->calendarItems());
    }

    // 42
    public function test_42_keep_hides_that_change_and_a_later_move_brings_a_new_item(): void
    {
        $g = FakeCalendar::install();
        [$e, $job, $v] = $this->movedOnce($g);
        $this->read();
        $item = $this->item('cal_moved:'.$v->id);

        $this->press('cal', $v->id.':keep', $this->fp($item, 'cal', $v->id.':keep'))
            ->assertSessionHas('success', 'Kept: Acme Awards stays on 3–4 Dec. I won’t ask about this change again.');
        $undo = $this->props()['flash']['undo'];
        $this->assertSame(['todo_undo', 'cal_moved:'.$v->id], [$undo['code'], $undo['id']]);
        $this->assertNull($this->item('cal_moved:'.$v->id, false));
        $this->assertSame(['2026-12-03', '2026-12-04'], $this->days($job));

        $g->change(self::ME, $e['id'], ['start' => ['date' => '2026-12-07'], 'end' => ['date' => '2026-12-09']]);
        $this->read();
        $this->read();
        $v3 = ChangeFacts::current($this->key($e));
        $this->assertNotSame($v->id, $v3->id);
        $this->assertSame('Your calendar moved Acme Awards to 7–8 Dec; the job is 3–4 Dec', $this->item('cal_moved:'.$v3->id)['title']);
    }

    // 42: an invitation (Google's versions carry your reply and the organiser, the feed's don't). Kept while Google
    // read it; then Google stops and the feed reads the same move: not asked again.
    public function test_42_a_move_you_kept_isnt_asked_again_when_the_feed_takes_over(): void
    {
        $vevent = fn (string $first, string $lastPlusOne) => "BEGIN:VEVENT\r\nUID:awards-1@google.com\r\nDTSTART;VALUE=DATE:{$first}\r\nDTEND;VALUE=DATE:{$lastPlusOne}\r\n"
            ."SUMMARY:Acme Awards\r\nORGANIZER;CN=Jo Bloggs:mailto:".self::ORGANISER."\r\nATTENDEE;CN=Alex Smith;PARTSTAT=ACCEPTED:mailto:".self::ME."\r\nEND:VEVENT\r\n";
        $body = $this->ics($vevent('20261203', '20261205'));
        $g = FakeCalendar::install([GmailClient::SCOPE]);
        Setting::put('calendar_ics_url', self::FEED);
        Http::fake(['calendar.example.test/*' => function () use (&$body) {
            return Http::response($body);
        }]);
        $this->assertSame('ics', CalendarReader::mode());
        $this->read();
        $key = CalendarEvent::query()->where('uid', 'awards-1@google.com')->sole()->event_key;
        $job = $this->onJob($key, 'Acme Awards', ['2026-12-03', '2026-12-04']);

        // Reconnect: Google's reading.
        Setting::put('google_scopes', FakeCalendar::ALL_SCOPES);
        $this->assertSame('api', CalendarReader::mode());
        $g->allDay(self::ME, 'Acme Awards', '2026-12-03', '2026-12-04', ['id' => 'awards1', 'iCalUID' => 'awards-1@google.com', 'organizer' => ['email' => self::ORGANISER],
            'attendees' => [['email' => self::ME, 'self' => true, 'responseStatus' => 'accepted'], ['email' => self::ORGANISER, 'organizer' => true]]]);
        $this->read();
        $g->change(self::ME, 'awards1', ['start' => ['date' => '2026-12-05'], 'end' => ['date' => '2026-12-07']]);
        $body = $this->ics($vevent('20261205', '20261207'));
        $this->read();
        $this->read();
        $v = ChangeFacts::current($key);
        $item = $this->item('cal_moved:'.$v->id);
        $this->press('cal', $v->id.':keep', $this->fp($item, 'cal', $v->id.':keep'))->assertSessionHas('success');
        $this->assertSame([], $this->calendarItems(), 'Kept');

        // Google stops: the feed again, with the same move.
        Setting::put('google_scopes', [GmailClient::SCOPE]);
        $this->assertSame('ics', CalendarReader::mode());
        $this->read();
        $this->read();
        $this->read();
        $this->assertNotSame($v->id, ChangeFacts::current($key)->id, 'The feed’s version of the same move');
        $this->assertSame([], array_column($this->calendarItems(), 'title'), 'The same move, already kept: not asked again');
        $this->assertSame(['2026-12-03', '2026-12-04'], $this->days($job));

        // A later move read by the feed is asked about.
        $body = $this->ics($vevent('20261208', '20261210'));
        $this->later(60);
        $this->read();
        $this->later(60);
        $this->read();
        $this->assertSame(['Your calendar moved Acme Awards to 8–9 Dec; the job is 3–4 Dec'], array_column($this->calendarItems(), 'title'));
    }

    // 43
    public function test_43_cancelled_with_a_hotel_booked_asks_and_no_cancels_the_job_with_no_telegram(): void
    {
        Setting::put('telegram_bot_token', '123:abc');
        Setting::put('telegram_chat_id', '42');
        $g = FakeCalendar::install();
        $e = $g->allDay(self::ME, 'Acme Awards', '2026-12-03', '2026-12-04');
        $this->read();
        $job = $this->onJob($this->key($e), 'Acme Awards', ['2026-12-03', '2026-12-04']);
        TravelItem::query()->create(['kind' => 'hotel', 'provider' => 'Acme Hotel', 'reference' => 'H-1', 'starts_on' => '2026-12-02', 'ends_on' => '2026-12-04',
            'amount_minor' => 12000, 'currency' => 'GBP', 'payment' => 'paid', 'source' => 'structured_data', 'work_job_id' => $job->id, 'status' => 'booked']);
        $g->cancel(self::ME, $e['id']);
        $this->read();
        $this->assertSame([], $this->calendarItems(), 'One check: not yet');
        $this->read();

        $v = CalendarEventVersion::query()->where('event_key', $this->key($e))->whereNull('superseded_at')->sole();
        $this->assertSame('cancelled', $v->missing_why);
        $item = $this->item('cal_gone:'.$v->id);
        $this->assertSame('Acme Awards: cancelled in your calendar; the hotel’s still booked', $item['title']);
        $this->assertSame('“Acme Awards” on 3–4 Dec was cancelled in your calendar (seen in two checks). In Expend the job is still booked.', $item['detail']);
        $this->assertSame(['Mark cancelled', 'Keep the job'], array_column($item['actions'], 'label'));

        $this->press('cal', $v->id.':cancel', $this->fp($item, 'cal', $v->id.':cancel'))
            ->assertSessionHas('success', 'Do they owe you anything for Acme Awards? For a cancellation fee, give it on the job’s page: '.url("/jobs/{$job->id}#cancel"));
        $this->assertSame('booked', $job->fresh()->status, 'It only asks');
        $next = $this->props()['flash']['follow_up'];
        $no = collect($next)->firstWhere('label', 'No');
        $this->assertSame(['job_cancel', $job->id.':none'], [$no['code'], $no['id']]);

        $this->press('job_cancel', $job->id.':none', $no['fp'])->assertSessionHas('success', fn (string $m) => str_starts_with($m, 'Cancelled'));
        $this->assertSame('cancelled', $job->fresh()->status);
        $this->assertSame(1, AuditEvent::query()->where('action', 'job.cancelled')->count());
        $this->assertNull($this->item('cal_gone:'.$v->id, false));
        $this->assertSame([], $g->telegram, 'Nothing about the calendar goes to Telegram');
    }

    // 43: one day of a job over several entries cancelled while the other entries are still in your calendar: the item
    // is about that day only, never Mark cancelled (whose follow-up cancels the whole job).
    public function test_43_one_cancelled_day_of_a_job_over_several_entries_offers_to_take_that_day_off_with_undo(): void
    {
        $g = FakeCalendar::install();
        $days = [];
        foreach (['2026-12-10', '2026-12-11', '2026-12-13', '2026-12-14'] as $date) {
            $days[$date] = $g->timed(self::ME, 'Acme Spring tour', $date.' 09:00', $date.' 22:00');
        }
        $this->read();
        $job = WorkJob::query()->create(['title' => 'Spring tour', 'starts_on' => '2026-12-10', 'ends_on' => '2026-12-14', 'status' => 'booked']);
        JobDay::query()->where('work_job_id', $job->id)->delete();
        foreach ($days as $date => $e) {
            $key = $this->key($e);
            JobDay::query()->create(['work_job_id' => $job->id, 'on_date' => $date, 'kind' => 'work', 'source' => 'calendar', 'calendar_key' => $key]);
            CalendarJobLink::query()->create(['event_key' => $key, 'event_uid' => $e['iCalUID'], 'event_starts_at' => $date.' 09:00:00',
                'summary' => 'Acme Spring tour', 'work_job_id' => $job->id, 'linked_by' => 'you']);
        }

        $g->cancel(self::ME, $days['2026-12-14']['id']);
        $this->read();
        $this->read();

        $v = CalendarEventVersion::query()->where('event_key', $this->key($days['2026-12-14']))->whereNull('superseded_at')->sole();
        $item = $this->item('cal_gone:'.$v->id);
        $this->assertSame('“Acme Spring tour” on 14 Dec was cancelled in your calendar; Spring tour still has 10–13 Dec', $item['title']);
        $this->assertSame('Seen in two checks. The job’s other days are still in your calendar, so the job stays booked. Take that day off the job, or keep it.', $item['detail']);
        $this->assertSame(['Take that day off the job', 'Keep'], array_column($item['actions'], 'label'));

        $this->press('cal', $v->id.':dropday', $this->fp($item, 'cal', $v->id.':dropday'))
            ->assertSessionHas('success', 'Taken off: Spring tour no longer has 14 Dec; it’s on 10–13 Dec.');
        $props = $this->props();
        $undo = $props['flash']['undo'];
        $this->assertSame(['cal', $v->id.':undropday'], [$undo['code'], $undo['id']]);
        $this->assertSame('booked', $job->fresh()->status);
        $this->assertSame(['2026-12-10', '2026-12-11', '2026-12-13'], $this->days($job));
        $this->assertSame('2026-12-13', $job->fresh()->ends_on->format('Y-m-d'));
        $this->assertNull($this->item('cal_gone:'.$v->id, false), 'Dealt with');

        $this->press('cal', $v->id.':undropday', $undo['fp'])->assertSessionHas('success', 'Undone: Spring tour is on 10–14 Dec again.');
        $this->assertSame(['2026-12-10', '2026-12-11', '2026-12-13', '2026-12-14'], $this->days($job));
        $item = $this->item('cal_gone:'.$v->id);
        $this->press('cal', $v->id.':keep', $this->fp($item, 'cal', $v->id.':keep'))->assertSessionHas('success', 'Kept: Spring tour keeps 14 Dec. I won’t ask about this again.');
        $this->assertSame('booked', $job->fresh()->status);
        $this->assertSame(0, AuditEvent::query()->where('action', 'job.cancelled')->count());
    }

    // 43: the last entry of the job left in your calendar going still asks about the whole job.
    public function test_43_the_last_entry_of_a_job_going_still_offers_mark_cancelled(): void
    {
        $g = FakeCalendar::install();
        $a = $g->allDay(self::ME, 'Acme Spring tour', '2026-12-10');
        $b = $g->allDay(self::ME, 'Acme Spring tour', '2026-12-11');
        $this->read();
        $job = $this->onJob($this->key($a), 'Spring tour', ['2026-12-10']);
        JobDay::query()->create(['work_job_id' => $job->id, 'on_date' => '2026-12-11', 'kind' => 'work', 'source' => 'calendar', 'calendar_key' => $this->key($b)]);
        CalendarJobLink::query()->create(['event_key' => $this->key($b), 'event_uid' => $b['iCalUID'], 'event_starts_at' => '2026-12-11 00:00:00',
            'summary' => 'Acme Spring tour', 'work_job_id' => $job->id, 'linked_by' => 'you']);
        $g->cancel(self::ME, $a['id']);
        $g->cancel(self::ME, $b['id']);
        $this->read();
        $this->read();

        $items = $this->calendarItems();
        $this->assertCount(2, $items);
        foreach ($items as $item) {
            $this->assertSame('Spring tour: cancelled in your calendar; the job’s still on', $item['title']);
            $this->assertSame(['Mark cancelled', 'Keep the job'], array_column($item['actions'], 'label'));
        }
    }

    // 44
    public function test_44_gone_from_the_feed_says_the_job_is_still_on(): void
    {
        Setting::put('calendar_ics_url', self::FEED);
        $body = $this->ics($this->vevent('rig-1', '20261203', 'Acme Awards'), $this->vevent('expo-1', '20261210', 'Acme Expo build'));
        Http::fake(['calendar.example.test/*' => function () use (&$body) {
            return Http::response($body);
        }]);
        $this->read();
        $key = CalendarEvent::query()->where('uid', 'rig-1')->sole()->event_key;
        $job = $this->onJob($key, 'Acme Awards', ['2026-12-03']);
        $body = $this->ics($this->vevent('expo-1', '20261210', 'Acme Expo build'));
        $this->read();
        $this->assertSame([], $this->calendarItems(), 'One check: not yet');
        $this->read();

        $v = CalendarEventVersion::query()->where('event_key', $key)->whereNull('superseded_at')->sole();
        $this->assertSame('gone', $v->missing_why);
        $item = $this->item('cal_gone:'.$v->id);
        $this->assertSame('Acme Awards: gone from your calendar; the job’s still on', $item['title']);
        $this->assertSame('“Acme Awards” on 3 Dec isn’t in your calendar any more (checked twice). In Expend the job is still booked.', $item['detail']);

        // Keep the job: it stays booked and isn't asked about again.
        $this->press('cal', $v->id.':keep', $this->fp($item, 'cal', $v->id.':keep'))->assertSessionHas('success', 'Kept: Acme Awards stays booked. I won’t ask about this again.');
        $this->assertSame('booked', $job->fresh()->status);
        $this->read();
        $this->assertNull($this->item('cal_gone:'.$v->id, false));
    }

    // 44: the same entry in a ticked crew calendar. Stored once (from your main calendar); when your own copy goes, the
    // crew calendar's copy takes over the row, so nothing says "cancelled in your calendar" while it's still there.
    public function test_44_an_entry_still_in_a_ticked_crew_calendar_isnt_called_cancelled(): void
    {
        $crew = 'crew-acme@group.calendar.google.com';
        $g = FakeCalendar::install();
        $g->calendar($crew, 'Acme crew', false, 'reader');
        $uid = 'awards-1@acme-events.example.test';
        $mine = $g->allDay(self::ME, 'Acme Awards', '2026-12-03', '2026-12-04', ['iCalUID' => $uid]);
        $g->allDay($crew, 'Acme Awards', '2026-12-03', '2026-12-04', ['iCalUID' => $uid]);
        $this->read();
        CalendarSource::query()->where('google_calendar_id', $crew)->update(['selected' => true]);
        $this->read();
        $key = $this->key($mine);
        $this->assertSame(1, CalendarEvent::query()->where('event_key', $key)->count(), 'Stored once');
        $job = $this->onJob($key, 'Acme Awards', ['2026-12-03', '2026-12-04']);

        $g->cancel(self::ME, $mine['id']);
        $this->read();
        $this->read();
        $this->read();

        $row = CalendarEvent::query()->where('event_key', $key)->sole();
        $this->assertSame(CalendarSource::query()->where('google_calendar_id', $crew)->value('id'), $row->source_id, 'Now held from the crew calendar');
        $this->assertSame('confirmed', $row->status);
        $this->assertSame([], array_column($this->calendarItems(), 'title'), 'Still in a ticked calendar (Acme crew): nothing to ask');
        $this->assertSame('booked', $job->fresh()->status);

        // Gone from the crew calendar too: now it is cancelled in your calendar.
        $g->cancel($crew, (string) $row->google_id);
        $this->read();
        $this->read();
        $v = CalendarEventVersion::query()->where('event_key', $key)->whereNull('superseded_at')->sole();
        $this->assertSame('cancelled', $v->missing_why);
        $this->assertNotNull($this->item('cal_gone:'.$v->id));
    }

    /** A hold from Acme Events on 12-14 Dec, waiting for your answer in your calendar. */
    private function hold(FakeCalendar $g): array
    {
        return $g->allDay(self::ME, 'Acme Expo (hold)', '2026-12-12', '2026-12-14', ['organizer' => ['email' => self::ORGANISER, 'displayName' => 'Jo Bloggs'],
            'attendees' => [['email' => self::ORGANISER, 'organizer' => true, 'responseStatus' => 'accepted'], ['email' => self::ME, 'self' => true, 'responseStatus' => 'needsAction']]]);
    }

    private function accept(FakeCalendar $g, array $e): void
    {
        $g->change(self::ME, $e['id'], ['attendees' => [['email' => self::ORGANISER, 'organizer' => true, 'responseStatus' => 'accepted'],
            ['email' => self::ME, 'self' => true, 'responseStatus' => 'accepted']]]);
    }

    private function opportunity(array $extra = []): Opportunity
    {
        return Opportunity::query()->create($extra + ['status' => 'held', 'title' => 'Acme Expo', 'client_name' => 'Acme Events', 'contact_email' => self::ORGANISER,
            'starts_on' => '2026-12-12', 'ends_on' => '2026-12-14', 'source' => 'gmail', 'found_by' => 'ai', 'evidence' => [], 'fingerprint' => Str::random(40),
            'first_seen_at' => '2026-11-10', 'last_seen_at' => '2026-11-10']);
    }

    // 45
    public function test_45_you_accepted_a_hold_and_mark_confirmed_confirms_it_with_undo(): void
    {
        $g = FakeCalendar::install();
        $o = $this->opportunity();
        $e = $this->hold($g);
        $this->read();
        $this->accept($g, $e);
        $this->read();
        $this->assertSame([], $this->calendarItems(), 'One check: not yet');
        $this->read();

        $v = ChangeFacts::current($this->key($e));
        $this->assertSame('accepted', $v->my_response);
        $item = $this->item('cal_accepted:'.$v->id);
        $this->assertSame('You accepted Acme Events’ hold for 12–14 Dec', $item['title']);
        $this->assertSame('In your calendar you said yes to “Acme Expo (hold)”. In Expend it’s still pencilled.', $item['detail']);
        $this->assertSame('/opportunities/'.$o->id, $item['href']);
        $this->assertSame(['Mark confirmed'], array_column(array_filter($item['actions'], fn ($a) => isset($a['code'])), 'label'));

        $this->press('cal', $v->id.':confirm', $this->fp($item, 'cal', $v->id.':confirm'))
            ->assertSessionHas('success', 'Confirmed: Acme Expo. Add it as a job when you’re ready.');
        $this->assertSame(['confirmed', 'you'], [$o->fresh()->status, $o->fresh()->decided_by]);
        $audit = AuditEvent::query()->where('action', 'opportunity.confirmed')->sole();
        $this->assertSame('you', $audit->actor);
        $props = $this->props();
        $this->assertNull(collect([...$props['items'], ...$props['below']])->firstWhere('key', 'cal_accepted:'.$v->id));
        $flash = $props['flash'];
        $this->assertSame(['opp_add', (string) $o->id], [$flash['follow_up'][0]['code'], $flash['follow_up'][0]['id']]);
        $undo = $flash['undo'];
        $this->assertSame(['cal', $v->id.':unconfirm'], [$undo['code'], $undo['id']]);

        $this->press('cal', $v->id.':unconfirm', $undo['fp'])->assertSessionHas('success', 'Undone: it’s pencilled again.');
        $this->assertSame(['held', null], [$o->fresh()->status, $o->fresh()->decided_by]);
        $this->assertSame(1, AuditEvent::query()->where('action', 'opportunity.reopened')->count());
        $this->assertNotNull($this->item('cal_accepted:'.$v->id, false), 'Back on the list');
    }

    // 45: an entry on a job confirms the job's opportunity (confirmLink)
    public function test_45_on_a_job_mark_confirmed_confirms_the_link(): void
    {
        $g = FakeCalendar::install();
        $e = $this->hold($g);
        $this->read();
        $job = $this->onJob($this->key($e), 'Acme Expo', ['2026-12-12', '2026-12-13', '2026-12-14']);
        $o = $this->opportunity(['work_job_id' => $job->id, 'found_by' => 'rules']);
        $this->accept($g, $e);
        $this->read();
        $this->read();

        $v = ChangeFacts::current($this->key($e));
        $item = $this->item('cal_accepted:'.$v->id);
        $this->press('cal', $v->id.':confirm', $this->fp($item, 'cal', $v->id.':confirm'))->assertSessionHas('success', 'Confirmed: Acme Expo.');
        $this->assertSame(['confirmed', 'you', $job->id], [$o->fresh()->status, $o->fresh()->decided_by, $o->fresh()->work_job_id]);
        $this->assertSame(1, AuditEvent::query()->where('action', 'opportunity.link_confirmed')->count());
        $this->assertNull($this->item('cal_accepted:'.$v->id, false));
    }

    // 45: an entry you organised, or a hold from someone else's domain, is not one
    public function test_45_a_hold_from_another_client_shows_nothing(): void
    {
        $g = FakeCalendar::install();
        $this->opportunity(['contact_email' => 'bookings@other-events.example.test', 'client_name' => 'Other Events']);
        $e = $this->hold($g);
        $this->read();
        $this->accept($g, $e);
        $this->read();
        $this->read();

        $this->assertSame([], $this->calendarItems());
    }

    // 46
    public function test_46_a_press_after_the_entry_changed_again_is_refused_and_changes_nothing(): void
    {
        $g = FakeCalendar::install();
        [$e, $job, $v] = $this->movedOnce($g);
        $this->read();
        $item = $this->item('cal_moved:'.$v->id);
        $fp = $this->fp($item, 'cal', $v->id.':move');

        $g->change(self::ME, $e['id'], ['start' => ['date' => '2026-12-08'], 'end' => ['date' => '2026-12-10']]);
        $this->read();

        $this->press('cal', $v->id.':move', $fp)->assertSessionHas('error', fn (string $m) => str_contains($m, 'changed'));
        $this->assertSame(['2026-12-03', '2026-12-04'], $this->days($job));
        $this->assertSame(0, AuditEvent::query()->where('action', 'job.days_changed')->count());
    }

    // 47
    public function test_47_calendar_items_stay_on_the_to_do_list_and_never_reach_telegram(): void
    {
        Setting::put('intel_cycle', 'on');
        Setting::put('telegram_bot_token', '123:abc');
        Setting::put('telegram_chat_id', '42');
        Setting::put('telegram_buttons_on', true);
        $g = FakeCalendar::install();
        [, , $v] = $this->movedOnce($g);
        $this->read();
        $title = 'Your calendar moved Acme Awards to 5–6 Dec; the job is 3–4 Dec';
        $this->assertSame($title, $this->item('cal_moved:'.$v->id)['title']);
        FindingsRegistry::sync();

        (new RecommendAlerts)->run(new CycleContext(runId: 1, deadline: now()->addMinute()));
        Telegram::sendTodo('42');
        $report = MorningReport::build(app(CycleRunner::class)->start('morning'));
        $text = MorningReport::telegram($report);

        $this->assertContains($title, array_column($report['found']['items'], 'title'), 'The overnight report page lists it');
        $this->assertStringNotContainsString('Your calendar', $text);
        $this->assertStringContainsString('No PO: Acme Awards', $text, 'Other news still goes');
        $this->assertStringNotContainsString('From your calendar', $text);
        $sent = implode("\n", array_map(fn ($m) => (string) ($m['text'] ?? ''), $g->telegram));
        $this->assertNotSame('', $sent, 'The Monday digest went');
        $this->assertStringNotContainsString('Your calendar', $sent, 'Not in an alert, the Monday digest or /todo');
        $this->assertStringNotContainsString('From your calendar', $sent);
        // The to-do page says so where it says the list goes to Telegram.
        $this->assertStringContainsString('The same list, except items from your calendar, comes to Telegram each Monday',
            (string) file_get_contents(resource_path('js/pages/todo.tsx')));
    }

    /** An unlinked PO from Acme Events starting $date, with PO number 4471. */
    private function po(string $date, array $extra = []): Document
    {
        $doc = Document::query()->create($extra + ['source' => 'gmail', 'kind' => 'po', 'original_name' => 'PO-4471.pdf', 'mime' => 'application/pdf', 'size' => 1,
            'sha256' => hash('sha256', 'po'.$date.json_encode($extra)), 'stored_path' => 'x', 'status' => 'extracted', 'received_at' => '2026-11-20 09:00:00',
            'extraction' => ['po' => ['po_number' => '4471', 'bill_to_name' => 'Acme Events']]]);
        DocumentFact::query()->create(['document_id' => $doc->id, 'field' => 'start_date', 'label' => 'Start date', 'value' => $date, 'quote' => $date,
            'verified' => true, 'on_date' => $date]);

        return $doc;
    }

    // 48
    public function test_48_a_po_for_a_day_on_one_booked_job_asks_to_link_them(): void
    {
        $g = FakeCalendar::install();
        $e = $g->allDay(self::ME, 'Acme rig', '2026-12-12');
        $this->read();
        $job = $this->onJob($this->key($e), 'Acme Awards', ['2026-12-12']);
        $doc = $this->po('2026-12-12');
        $v = ChangeFacts::current($this->key($e));

        $item = $this->item('po_job:'.$doc->id.':'.$job->id);
        $this->assertSame('A PO for 12 Dec arrived; your calendar has “Acme rig” that day', $item['title']);
        $this->assertSame('PO 4471 from Acme Events · “Acme rig” is on Acme Awards. Link the PO to it?', $item['detail']);
        $this->assertSame('calendar.po_entry', $item['code']);
        $this->assertSame('/documents/'.$doc->id, $item['href']);
        $this->assertSame(['Link them', 'Not this'], array_column($item['actions'], 'label'));

        $this->press('calpo', $doc->id.':'.$v->id.':link', $this->fp($item, 'calpo', $doc->id.':'.$v->id.':link'))
            ->assertSessionHas('success', 'Linked: PO 4471 is on Acme Awards now.');
        $this->assertSame([$job->id, 'you'], [$doc->fresh()->work_job_id, $doc->fresh()->job_linked_by]);
        $props = $this->props();
        $this->assertNull(collect([...$props['items'], ...$props['below']])->firstWhere('key', 'po_job:'.$doc->id.':'.$job->id));
        $undo = $props['flash']['undo'];
        $this->press('calpo', $doc->id.':'.$v->id.':unlink', $undo['fp'])->assertSessionHas('success', 'Undone: PO 4471 isn’t on Acme Awards any more.');
        $this->assertNull($doc->fresh()->work_job_id);
        $this->assertNotContains($job->id, $doc->fresh()->job_rejected ?? [], 'Undo isn’t “not this job”');

        // Not this: never suggested for that job again.
        $item = $this->item('po_job:'.$doc->id.':'.$job->id);
        $this->press('calpo', $doc->id.':'.$v->id.':no', $this->fp($item, 'calpo', $doc->id.':'.$v->id.':no'))
            ->assertSessionHas('success', 'Got it: PO 4471 isn’t for Acme Awards. It won’t be suggested for it again.');
        $this->assertContains($job->id, $doc->fresh()->job_rejected);
        $this->read();
        $this->assertNull($this->item('po_job:'.$doc->id.':'.$job->id, false));
    }

    // 48: deploy day, before Reconnect (the secret address only): the to-do list stays as it was, so no PO item yet.
    public function test_48_before_google_reads_your_calendar_a_po_shows_nothing(): void
    {
        Setting::put('calendar_ics_url', self::FEED);
        Http::fake(['calendar.example.test/*' => Http::response($this->ics($this->vevent('rig-1', '20261212', 'Acme rig')))]);
        $this->assertSame('ics', CalendarReader::mode());
        $this->read();
        $key = CalendarEvent::query()->where('uid', 'rig-1')->sole()->event_key;
        $job = $this->onJob($key, 'Acme Awards', ['2026-12-12']);
        $doc = $this->po('2026-12-12');

        $this->assertSame([], $this->calendarItems());
        $this->assertNull($this->item('po_job:'.$doc->id.':'.$job->id, false));
    }

    // 48: two jobs that day, or a job not booked
    public function test_48_an_entry_named_like_its_job_isnt_said_twice(): void
    {
        $g = FakeCalendar::install();
        $e = $g->allDay(self::ME, 'New Year party', '2026-12-31');
        $this->read();
        $job = $this->onJob($this->key($e), 'New Year party', ['2026-12-31']);
        $doc = $this->po('2026-12-31');

        $item = $this->item('po_job:'.$doc->id.':'.$job->id);
        $this->assertSame('PO 4471 from Acme Events · “New Year party” is a booked job. Link the PO to it?', $item['detail']);
    }

    public function test_48_two_jobs_on_the_day_show_nothing(): void
    {
        $g = FakeCalendar::install();
        $a = $g->allDay(self::ME, 'Acme rig', '2026-12-12');
        $b = $g->timed(self::ME, 'Other gig', '2026-12-12 18:00', '2026-12-12 22:00');
        $this->read();
        $this->onJob($this->key($a), 'Acme Awards', ['2026-12-12']);
        $this->onJob($this->key($b), 'Other gig', ['2026-12-12']);
        $this->po('2026-12-12');

        $this->assertSame([], $this->calendarItems());
    }

    // 48a
    public function test_48a_an_open_possible_link_from_the_po_pass_holds_the_item_back(): void
    {
        $g = FakeCalendar::install();
        $e = $g->allDay(self::ME, 'Acme rig', '2026-12-12');
        $this->read();
        $job = $this->onJob($this->key($e), 'Acme Awards', ['2026-12-12']);
        $doc = $this->po('2026-12-12');
        $find = JobFind::query()->create(['work_job_id' => $job->id, 'type' => 'document', 'ref' => (string) $doc->id, 'status' => 'possible',
            'label' => 'PO 4471', 'detail' => 'It mentions Acme Events and the job’s dates']);

        $this->assertNull($this->item('po_job:'.$doc->id.':'.$job->id, false), 'The job page already asks');

        // Rejected there: job_rejected stops it too.
        $find->update(['status' => 'rejected']);
        app(JobFinder::class)->rejectDocumentFor($doc, $job, 'Not this job');
        $this->assertNull($this->item('po_job:'.$doc->id.':'.$job->id, false));

        // Linked by M's pass: on the job, no item.
        $other = $this->po('2026-12-12', ['original_name' => 'PO-4472.pdf']);
        $other->update(['work_job_id' => $job->id, 'job_linked_by' => 'rules']);
        $this->assertNull($this->item('po_job:'.$other->id.':'.$job->id, false));
    }

    // 49
    public function test_49_in_a_locked_year_move_still_works_says_so_and_writes_nothing_to_the_ledger(): void
    {
        $g = FakeCalendar::install();
        [, $job, $v] = $this->movedOnce($g);
        $year = TaxYear::track('2026-27');
        $year->update(['locked_at' => now()]);
        $this->read();
        $allocations = Allocation::query()->count();

        $item = $this->item('cal_moved:'.$v->id);
        $this->assertStringEndsWith('2026-27 is locked: only the job’s days change, nothing in your accounts.', $item['detail']);
        $this->press('cal', $v->id.':move', $this->fp($item, 'cal', $v->id.':move'))->assertSessionHas('success', 'Moved: Acme Awards is now 5–6 Dec.');
        $this->assertSame(['2026-12-05', '2026-12-06'], $this->days($job));
        $this->assertSame($allocations, Allocation::query()->count());
    }

    private function ics(string ...$events): string
    {
        return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:test\r\n".implode('', $events)."END:VCALENDAR\r\n";
    }

    /** An all-day entry on $day (Ymd). */
    private function vevent(string $uid, string $day, string $summary): string
    {
        $end = CarbonImmutable::parse($day)->addDay()->format('Ymd');

        return "BEGIN:VEVENT\r\nUID:{$uid}\r\nDTSTART;VALUE=DATE:{$day}\r\nDTEND;VALUE=DATE:{$end}\r\nSUMMARY:{$summary}\r\nEND:VEVENT\r\n";
    }
}
