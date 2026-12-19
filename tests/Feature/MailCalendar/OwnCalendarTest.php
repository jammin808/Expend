<?php

namespace Tests\Feature\MailCalendar;

use App\Domain\Calendar\CalendarReader;
use App\Domain\Calendar\OwnCalendarPlan;
use App\Domain\Calendar\OwnCalendarWriter;
use App\Domain\Google\CalendarApi;
use App\Domain\Google\GoogleAuth;
use App\Jobs\SyncCalendar;
use App\Jobs\WriteOwnCalendar;
use App\Models\AuditEvent;
use App\Models\CalendarEvent;
use App\Models\CalendarSource;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\JobCandidate;
use App\Models\Opportunity;
use App\Models\OwnCalendarEvent;
use App\Models\Setting;
use App\Models\User;
use App\Models\WorkJob;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use LogicException;
use Tests\TestCase;

/**
 * Stage C, C6: Expend's own "Expend" calendar in Google. Made once, then written by difference only (a hash per event),
 * in batches of at most 50, with fixed ids and a hidden mark so nothing is written twice; nobody is ever emailed; no
 * amounts anywhere; no reminders; only to the calendar Expend made. Deleted in Google: switched off, never made again.
 */
class OwnCalendarTest extends TestCase
{
    use RefreshDatabase;

    private const ME = FakeCalendar::ACCOUNT;

    private const AMOUNT = '/[£€$]|\d+\.\d{2}/u';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Sleep::fake();
        Queue::fake();
        Carbon::setTestNow(CarbonImmutable::parse('2026-11-24 10:00:00'));
        Setting::put('google_client_id', 'abc.apps.googleusercontent.com');
        Setting::put('google_client_secret', 'shh');
        Setting::put('job_finder_auto', false);
        Setting::put('scottish_taxpayer', true); // no July payment: the tax dates in these tests are the January ones
    }

    private function later(int $minutes = 15): void
    {
        Carbon::setTestNow(Carbon::now()->addMinutes($minutes));
    }

    private function write(string $trigger = 'schedule'): array
    {
        return (new OwnCalendarWriter)->run($trigger);
    }

    private function job(string $title, array $dates, array $extra = []): WorkJob
    {
        return WorkJob::query()->create($extra + ['title' => $title, 'starts_on' => $dates[0], 'ends_on' => end($dates), 'status' => 'booked']);
    }

    private function own(): string
    {
        return (string) Setting::get('own_calendar_id');
    }

    /** @return array<string, array<string, mixed>> the events in Expend's calendar (not cancelled), by title */
    private function events(FakeCalendar $g): array
    {
        $out = [];
        foreach ($g->calendars[$this->own()]['items'] ?? [] as $item) {
            if (($item['status'] ?? '') !== 'cancelled') {
                $out[(string) $item['summary']] = $item;
            }
        }

        return $out;
    }

    /** @return list<array{method:string, path:string, body:?array}> the batch parts sent (event writes) */
    private function parts(FakeCalendar $g): array
    {
        return array_values(array_filter($g->writes, fn ($w) => str_starts_with($w['path'], '/calendar/v3/')));
    }

    private function partsIn(array $batch): int
    {
        return substr_count((string) $batch['body'], 'Content-Type: application/http');
    }

    // 50
    public function test_50_the_first_run_makes_the_expend_calendar_and_writes_each_event_once_with_its_fixed_id(): void
    {
        $g = FakeCalendar::install();
        $rig = $this->job('Acme Awards rig', ['2026-12-03', '2026-12-04']);

        $result = $this->write();

        $this->assertTrue($result['ran'] && $result['ok'], (string) $result['message']);
        $this->assertSame(['method' => 'POST', 'path' => 'calendars'], array_intersect_key($g->writes[0], ['method' => 1, 'path' => 1]));
        $this->assertSame(OwnCalendarWriter::NAME, $g->writes[0]['body']['summary']);
        $this->assertSame('Europe/London', $g->writes[0]['body']['timeZone']);
        $this->assertMatchesRegularExpression('/^expend\d+@group\.calendar\.google\.com$/', $this->own());
        $created = AuditEvent::query()->where('action', 'calendar.own_created')->sole();
        $this->assertSame('system', $created->actor);
        $this->assertSame($this->own(), $created->after['calendar']);

        $events = $this->events($g);
        $job = $events['Acme Awards rig'];
        $this->assertSame(['date' => '2026-12-03'], $job['start']);
        $this->assertSame(['date' => '2026-12-05'], $job['end'], 'All day: Google’s end is the day after the last');
        $this->assertSame('9', $job['colorId']);
        $this->assertStringStartsWith('Confirmed', $job['description']);
        $this->assertStringContainsString('Open in Expend: '.url('/jobs/'.$rig->id), $job['description']);
        $this->assertArrayHasKey('Tax return 2025-26 due', $events);
        $this->assertArrayHasKey('Tax payment due (2025-26 balance)', $events);
        foreach ($events as $title => $event) {
            $this->assertMatchesRegularExpression('/^[a-f0-9]{40}$/', $event['id'], $title);
            $this->assertMatchesRegularExpression('/^[a-v0-9]{5,1024}$/', $event['id'], 'Inside Google’s base32hex');
            $this->assertSame(OwnCalendarPlan::eventId($this->own(), $event['extendedProperties']['private']['expend_ref']), $event['id']);
            $this->assertSame('1', $event['extendedProperties']['private']['expend']);
            $this->assertSame('transparent', $event['transparency'], 'Never makes you look busy');
            $this->assertSame(['useDefault' => false, 'overrides' => []], $event['reminders'], 'No pop-ups');
            $this->assertArrayNotHasKey('attendees', $event);
        }

        $batch = $g->requestsTo('batch');
        $this->assertCount(1, $batch);
        $parts = $this->parts($g);
        $this->assertCount(count($events), $parts);
        $this->assertSame(['POST'], array_values(array_unique(array_column($parts, 'method'))));
        $this->assertSame(count($parts), substr_count($batch[0]['body'], '?sendUpdates=none HTTP/1.1'), 'Nobody is ever emailed');
        $this->assertStringNotContainsString('sendUpdates=all', $batch[0]['body']);
        $this->assertSame(count($events), OwnCalendarEvent::query()->where('status', 'written')->where('calendar_id', $this->own())->count());

        $audit = AuditEvent::query()->where('action', 'calendar.own_written')->sole();
        $this->assertSame('system', $audit->actor);
        $this->assertSame(count($events), $audit->after['inserted']);
        $this->assertSame(0, $audit->after['failed']);
        $this->assertContains('job:'.$rig->id.':2026-12-03', $audit->after['refs']);
        $this->assertStringStartsWith('Last written 10:00: '.count($events).' changes.', OwnCalendarWriter::status());
    }

    public function test_50_a_job_over_days_apart_is_one_event_per_run_of_days_and_a_cancelled_job_comes_off(): void
    {
        $g = FakeCalendar::install();
        $job = $this->job('Acme Expo', ['2026-12-01', '2026-12-05']);
        $job->days()->whereIn('on_date', ['2026-12-03'])->delete();
        $this->write();
        $runs = array_values(array_filter($this->parts($g), fn ($p) => ($p['body']['summary'] ?? '') === 'Acme Expo'));
        $this->assertSame([['2026-12-01', '2026-12-03'], ['2026-12-04', '2026-12-06']],
            array_map(fn ($p) => [$p['body']['start']['date'], $p['body']['end']['date']], $runs));

        $this->later();
        $job->update(['status' => 'cancelled']);
        $result = $this->write();
        $this->assertSame(2, $result['deleted']);
        $this->assertArrayNotHasKey('Acme Expo', $this->events($g));
        $this->assertSame(['DELETE', 'DELETE'], array_column(array_slice($this->parts($g), -2), 'method'));
    }

    // 51
    public function test_51_no_amounts_anywhere_on_the_calendar(): void
    {
        $g = FakeCalendar::install();
        $acme = Client::query()->create(['name' => 'Acme Events £1,200 retainer']);
        $done = $this->job('Acme £500 day rig', ['2026-11-10'], ['client_id' => $acme->id, 'location' => 'Hall 3, £20 parking']);
        $this->job('Acme Awards 2,000.00 GBP', ['2026-12-03'], ['client_id' => $acme->id, 'location' => 'Birmingham']);
        Invoice::query()->create(['status' => 'issued', 'number' => 'INV-0042', 'work_job_id' => $done->id, 'client_id' => $acme->id, 'currency' => 'GBP',
            'total_minor' => 65000, 'bill_to_name' => 'Acme Events', 'issue_date' => '2026-11-20', 'due_date' => '2026-12-20']);
        Opportunity::query()->create(['status' => 'held', 'title' => 'Acme Expo $300 a day', 'client_name' => 'Acme Events', 'starts_on' => '2026-12-12',
            'ends_on' => '2026-12-14', 'source' => 'gmail', 'found_by' => 'ai', 'evidence' => [], 'fingerprint' => Str::random(40),
            'first_seen_at' => '2026-11-10', 'last_seen_at' => '2026-11-10']);

        $this->assertTrue($this->write()['ok']);

        $bodies = array_filter(array_column($this->parts($g), 'body'));
        $this->assertGreaterThanOrEqual(5, count($bodies));
        foreach ($bodies as $body) {
            $this->assertDoesNotMatchRegularExpression(self::AMOUNT, json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $body['summary']);
        }
        $events = $this->events($g);
        $this->assertArrayHasKey('Invoiced: Acme day rig', $events);
        $this->assertSame('Invoiced · Acme Events retainer · Hall 3, parking'."\n\nOpen in Expend: ".url('/jobs/'.$done->id), $events['Invoiced: Acme day rig']['description']);
        $this->assertArrayHasKey('Acme Awards', $events);
        $this->assertArrayHasKey('Pencilled: Acme Expo', $events, '“$300 a day” is a rate: it goes whole');
        $this->assertArrayHasKey('Due: INV-0042 · Acme Events retainer', $events);
        $this->assertSame(['date' => '2026-12-20'], $events['Due: INV-0042 · Acme Events retainer']['start']);
        $this->assertArrayNotHasKey('totalAmount', $events['Acme Awards']);
    }

    // 51: every shape of amount a typed title can carry
    public function test_51_clean_takes_out_every_shape_of_amount_and_keeps_the_rest(): void
    {
        foreach ([
            'Acme rig £450' => 'Acme rig', 'Acme rig GBP 450' => 'Acme rig', 'Acme rig GBP450' => 'Acme rig', 'Acme rig 450 GBP' => 'Acme rig',
            'Acme rig 450GBP' => 'Acme rig', 'Acme rig ¥45000' => 'Acme rig', 'Acme rig CHF 450' => 'Acme rig', 'Acme rig 450 day rate' => 'Acme rig',
            'Acme rig @ 450/day' => 'Acme rig', 'Acme rig 1.2k' => 'Acme rig', 'Acme rig 450.00' => 'Acme rig', 'Acme rig 30/hr' => 'Acme rig',
            'Acme rig 450 per day' => 'Acme rig', 'Acme rig 450 a day' => 'Acme rig', 'Acme 450€ show' => 'Acme show', 'Acme rig 2k pounds' => 'Acme rig',
            'Acme rig 15k' => 'Acme rig', 'Acme £500 day rig' => 'Acme day rig',
            // Not amounts: kept.
            'Acme 4K LED wall' => 'Acme 4K LED wall', '2 day rig' => '2 day rig', 'Acme Awards 2026' => 'Acme Awards 2026', 'Hall 3' => 'Hall 3',
            'Acme rig 3 days' => 'Acme rig 3 days', 'Acme 2 shows a day' => 'Acme 2 shows a day',
        ] as $typed => $shown) {
            $this->assertSame($shown, OwnCalendarPlan::clean($typed), $typed);
            $this->assertDoesNotMatchRegularExpression('/\p{Sc}|\b(?:GBP|EUR|USD|CHF)\b|\d+\.\d{2}/u', OwnCalendarPlan::clean($typed), $typed);
        }
    }

    // 52
    public function test_52_a_second_run_with_nothing_changed_asks_google_nothing(): void
    {
        $g = FakeCalendar::install();
        $this->job('Acme Awards rig', ['2026-12-03']);
        $this->write();
        $calls = count($g->requests);
        $result = Setting::get('own_calendar_result');
        $audits = AuditEvent::query()->count();

        $this->later();
        $again = $this->write();

        $this->assertTrue($again['ran'] && $again['ok']);
        $this->assertSame(0, $again['inserted'] + $again['updated'] + $again['deleted']);
        $this->assertSame($calls, count($g->requests), 'No Google call at all');
        $this->assertSame($audits, AuditEvent::query()->count(), 'Nothing audited when nothing was written');
        $this->assertSame($result, Setting::get('own_calendar_result'), 'Nothing new to say: the result isn’t written again');

        // After an hour with nothing to write, the result is written again (Health sees the writer is alive).
        $this->later(60);
        $this->write();
        $this->assertSame($calls, count($g->requests));
        $this->assertNotSame($result['at'], Setting::get('own_calendar_result')['at']);
        $this->assertSame($result['written_at'], Setting::get('own_calendar_result')['written_at']);
    }

    // 53: a bill shows only within 60 days of the job finishing (as "Done?" and the invoice nudges): an old unbilled
    // job doesn't become a bar months long, and a job invoiced long after gets no "✓ Billed" bar.
    public function test_53_bills_show_only_within_60_days_of_the_job_finishing(): void
    {
        $g = FakeCalendar::install();
        $this->job('Acme Panto get-out', ['2026-01-12']);                  // 10 months ago, never billed
        $this->job('Acme Gala', ['2026-09-24']);                          // its bill began 60 days ago: still shown
        $late = $this->job('Acme Expo', ['2026-06-01']);                  // invoiced 3 months after
        Invoice::query()->create(['status' => 'issued', 'number' => 'INV-0050', 'work_job_id' => $late->id, 'currency' => 'GBP', 'total_minor' => 1000,
            'bill_to_name' => 'Acme Events', 'issue_date' => '2026-09-01', 'due_date' => '2026-10-01', 'issued_at' => '2026-09-01 09:00:00']);
        $this->write();

        $events = $this->events($g);
        $this->assertArrayHasKey('Acme Panto get-out', $events, 'The job itself stays');
        $this->assertArrayNotHasKey('Bill: Acme Panto get-out', $events);
        $this->assertSame(['2026-09-25', '2026-11-25'], [$events['Bill: Acme Gala']['start']['date'], $events['Bill: Acme Gala']['end']['date']]);
        $this->assertArrayHasKey('Invoiced: Acme Expo', $events);
        $this->assertArrayNotHasKey('✓ Billed: Acme Expo', $events);

        // A day later the Gala's bill comes off (the to-do list asks about it no more either).
        Carbon::setTestNow(Carbon::now()->addDay());
        $this->write();
        $this->assertArrayNotHasKey('Bill: Acme Gala', $this->events($g));
    }

    // 53
    public function test_53_a_job_invoiced_turns_invoiced_and_its_bill_turns_billed(): void
    {
        $g = FakeCalendar::install();
        $acme = Client::query()->create(['name' => 'Acme Events']);
        $job = $this->job('Acme Awards rig', ['2026-11-10', '2026-11-11'], ['client_id' => $acme->id]);
        $this->write();
        $events = $this->events($g);
        $this->assertSame('9', $events['Acme Awards rig']['colorId']);
        $bill = $events['Bill: Acme Awards rig'];
        $this->assertSame(['2026-11-12', '2026-11-25'], [$bill['start']['date'], $bill['end']['date']], 'From the day after the job to today');
        $this->assertSame('11', $bill['colorId']);
        $this->assertStringStartsWith('Not invoiced yet.', $bill['description']);
        $ids = [$events['Acme Awards rig']['id'], $bill['id']];

        $this->later();
        Invoice::query()->create(['status' => 'issued', 'number' => 'INV-0042', 'work_job_id' => $job->id, 'client_id' => $acme->id, 'currency' => 'GBP',
            'total_minor' => 65000, 'bill_to_name' => 'Acme Events', 'issue_date' => '2026-11-20', 'due_date' => '2026-12-20', 'issued_at' => '2026-11-20 09:00:00']);
        $result = $this->write();

        $this->assertSame(['inserted' => 1, 'updated' => 2, 'deleted' => 0], array_intersect_key($result, ['inserted' => 1, 'updated' => 1, 'deleted' => 1]));
        $events = $this->events($g);
        $this->assertSame('6', $events['Invoiced: Acme Awards rig']['colorId']);
        $this->assertStringStartsWith('Invoiced · Acme Events', $events['Invoiced: Acme Awards rig']['description']);
        $billed = $events['✓ Billed: Acme Awards rig'];
        $this->assertSame(['2026-11-12', '2026-11-21'], [$billed['start']['date'], $billed['end']['date']], 'Ends on the day it was invoiced');
        $this->assertStringStartsWith('Invoiced on 20 Nov 2026.', $billed['description']);
        $this->assertSame($ids, [$events['Invoiced: Acme Awards rig']['id'], $billed['id']], 'The same events, changed');
        $this->assertArrayNotHasKey('Acme Awards rig', $events);
        $this->assertArrayNotHasKey('Bill: Acme Awards rig', $events);
        $this->assertSame('4', $events['Due: INV-0042 · Acme Events']['colorId']);
        $this->assertSame(['PUT', 'PUT', 'POST'], array_column(array_slice($this->parts($g), -3), 'method'));
    }

    // 54
    public function test_54_an_insert_google_already_has_goes_again_as_an_update_in_the_next_batch(): void
    {
        $g = FakeCalendar::install();
        $ref = 'job:'.$this->job('Acme Awards rig', ['2026-12-03'])->id.':2026-12-03'; // ids aren't 1 on MariaDB
        $this->write();
        // Google has the event but Expend lost its record (an answer that never came back).
        OwnCalendarEvent::query()->where('ref', $ref)->delete();
        $batches = count($g->requestsTo('batch'));

        $this->later();
        $result = $this->write();

        $this->assertTrue($result['ok']);
        $this->assertSame(['inserted' => 0, 'updated' => 1], array_intersect_key($result, ['inserted' => 1, 'updated' => 1]));
        $this->assertSame($batches + 2, count($g->requestsTo('batch')), 'The update went in the next batch');
        $id = OwnCalendarPlan::eventId($this->own(), $ref);
        $this->assertSame([['POST', '/calendar/v3/calendars/'.$this->own().'/events'], ['PUT', '/calendar/v3/calendars/'.$this->own().'/events/'.$id]],
            array_map(fn ($w) => [$w['method'], $w['path']], array_slice($this->parts($g), -2)));
        $this->assertSame('written', OwnCalendarEvent::query()->where('ref', $ref)->sole()->status);
        $this->assertCount(1, array_filter($this->events($g), fn ($e) => $e['id'] === $id));
    }

    public function test_54_the_calendar_deleted_in_google_switches_writing_off_and_it_is_never_made_again(): void
    {
        $g = FakeCalendar::install();
        $this->job('Acme Awards rig', ['2026-12-03']);
        $this->write();
        $own = $this->own();
        $g->dropCalendar($own); // you deleted it in Google

        $this->later();
        $this->job('Acme Expo', ['2026-12-12']);
        $result = $this->write();

        $this->assertFalse($result['ok']);
        $this->assertSame(OwnCalendarWriter::REMOVED, $result['message']);
        $this->assertFalse(Setting::get('own_calendar_on'));
        $this->assertNull(Setting::get('own_calendar_id'));
        $this->assertSame(0, OwnCalendarEvent::query()->count());
        $this->assertSame(OwnCalendarWriter::REMOVED, OwnCalendarWriter::status());
        $removed = AuditEvent::query()->where('action', 'calendar.own_removed_in_google')->sole();
        $this->assertSame(['calendar' => $own], $removed->before);
        $this->assertSame(0, AuditEvent::query()->where('action', 'calendar.own_written')->where('id', '>', $removed->id)->count());

        $calls = count($g->requests);
        $this->later();
        $this->assertFalse($this->write()['ran']);
        SyncCalendar::after('api');
        Queue::assertNotPushed(WriteOwnCalendar::class);
        $this->assertSame($calls, count($g->requests), 'Nothing asked of Google');
        $this->assertSame(1, count(array_filter($g->writes, fn ($w) => $w['path'] === 'calendars')), 'Never made again');
    }

    public function test_54_the_daily_check_finding_the_calendar_gone_switches_off_too(): void
    {
        $g = FakeCalendar::install();
        $this->job('Acme Awards rig', ['2026-12-03']);
        $this->write();
        $g->dropCalendar($this->own());

        $this->later();
        $result = $this->write('check');

        $this->assertSame(OwnCalendarWriter::REMOVED, $result['message']);
        $this->assertFalse(Setting::get('own_calendar_on'));
        $this->assertSame(OwnCalendarWriter::REMOVED, OwnCalendarWriter::status());
        $this->assertSame(1, count(array_filter($g->writes, fn ($w) => $w['path'] === 'calendars')), 'Never made again');
    }

    public function test_54_one_odd_not_found_with_the_calendar_still_there_doesnt_switch_off(): void
    {
        $g = FakeCalendar::install();
        $this->job('Acme Awards rig', ['2026-12-03']);
        $this->write();
        $this->later();
        $this->job('Acme Expo', ['2026-12-12']);
        $g->failPart('Acme Expo', 404);

        $result = $this->write();

        $this->assertSame(1, $result['failed']);
        $this->assertTrue(Setting::get('own_calendar_on'));
        $this->assertNotNull(Setting::get('own_calendar_id'));
        $this->assertSame('GET calendars/'.$this->own(), $g->calls[array_key_last($g->calls)], 'Asked once whether the calendar is still there');
        $this->assertSame(OwnCalendarWriter::FAILED, OwnCalendarWriter::status());
        $this->later();
        $this->assertSame(1, $this->write()['inserted']);
    }

    // 55
    public function test_55_many_changes_go_in_batches_of_at_most_50_and_one_refused_doesnt_stop_the_others(): void
    {
        $g = FakeCalendar::install();
        $start = CarbonImmutable::parse('2026-12-01');
        foreach (range(1, 120) as $i) {
            $this->job(sprintf('Acme job %03d', $i), [$start->addDays($i)->format('Y-m-d')]);
        }
        $g->failPart('Acme job 007', 500);

        $result = $this->write();

        $total = count((new OwnCalendarPlan)->desired());
        $this->assertGreaterThan(120, $total);
        $batches = $g->requestsTo('batch');
        $this->assertSame((int) ceil($total / 50), count($batches));
        foreach ($batches as $batch) {
            $this->assertLessThanOrEqual(50, $this->partsIn($batch));
        }
        $this->assertSame($total, array_sum(array_map(fn ($b) => $this->partsIn($b), $batches)));
        $this->assertSame(['inserted' => $total - 1, 'failed' => 1], array_intersect_key($result, ['inserted' => 1, 'failed' => 1]));
        $this->assertFalse($result['ok']);
        $this->assertSame(OwnCalendarWriter::FAILED, $result['message']);
        $this->assertArrayNotHasKey('Acme job 007', $this->events($g));
        $this->assertArrayHasKey('Acme job 120', $this->events($g));
        $failed = OwnCalendarEvent::query()->where('status', 'failed')->sole();
        $this->assertStringStartsWith('Google said:', $failed->error);
        $audit = AuditEvent::query()->where('action', 'calendar.own_written')->sole();
        $this->assertSame(['inserted' => $total - 1, 'updated' => 0, 'deleted' => 0, 'failed' => 1, 'waiting' => 0],
            array_intersect_key($audit->after, ['inserted' => 1, 'updated' => 1, 'deleted' => 1, 'failed' => 1, 'waiting' => 1]));
        $this->assertCount(50, $audit->after['refs']);
        $this->assertSame(OwnCalendarWriter::FAILED, OwnCalendarWriter::status());

        // The next run sends only the one refused.
        $this->later();
        $again = $this->write();
        $this->assertTrue($again['ok']);
        $this->assertSame(1, $again['inserted']);
        $this->assertSame(1, $this->partsIn($g->requestsTo('batch')[count($batches)]));
        $this->assertArrayHasKey('Acme job 007', $this->events($g));
        $this->assertNull(Setting::get('own_calendar_result')['failing_since']);
    }

    public function test_55_at_most_200_changes_a_run_and_the_rest_follow(): void
    {
        $g = FakeCalendar::install();
        $start = CarbonImmutable::parse('2026-12-01');
        foreach (range(1, 205) as $i) {
            $this->job(sprintf('Acme job %03d', $i), [$start->addDays($i)->format('Y-m-d')]);
        }
        $total = count((new OwnCalendarPlan)->desired());

        $result = $this->write();
        $this->assertSame(OwnCalendarWriter::MAX_CHANGES, $result['inserted']);
        $this->assertSame($total - OwnCalendarWriter::MAX_CHANGES, $result['waiting']);
        $this->assertArrayHasKey('Tax return 2025-26 due', $this->events($g), 'The nearest dates first');
        $this->assertStringEndsWith('More follow in the next few minutes.', OwnCalendarWriter::status());

        $this->later();
        $this->assertSame($total - OwnCalendarWriter::MAX_CHANGES, $this->write()['inserted']);
        $this->assertCount($total, $this->events($g));
    }

    public function test_55_google_asking_to_slow_down_leaves_the_part_for_next_time(): void
    {
        $g = FakeCalendar::install();
        $rig = $this->job('Acme Awards rig', ['2026-12-03']);
        $g->failPart('Acme Awards rig', 429);

        $result = $this->write();

        $this->assertTrue($result['ok']);
        $this->assertSame(1, $result['waiting']);
        $this->assertSame(0, OwnCalendarEvent::query()->where('ref', 'job:'.$rig->id.':2026-12-03')->count());
        $this->later();
        $this->assertSame(1, $this->write()['inserted']);
        $this->assertArrayHasKey('Acme Awards rig', $this->events($g));
    }

    // 56
    public function test_56_without_the_permission_or_switched_off_nothing_is_asked_and_settings_says_why(): void
    {
        $g = FakeCalendar::install([...array_diff(FakeCalendar::ALL_SCOPES, [CalendarApi::OWN])]);
        $this->job('Acme Awards rig', ['2026-12-03']);

        $this->assertFalse($this->write()['ran']);
        $this->assertSame([], $g->requests);
        $this->assertSame(OwnCalendarWriter::NOT_ALLOWED, OwnCalendarWriter::status());
        $this->assertStringContainsString(GoogleAuth::BUTTON, OwnCalendarWriter::status());
        $this->artisan('ledger:own-calendar', ['--check' => true])->expectsOutputToContain('Google hasn’t allowed Expend to keep its own calendar.')->assertSuccessful();
        SyncCalendar::after('api');
        Queue::assertNotPushed(WriteOwnCalendar::class);

        Setting::put('google_scopes', FakeCalendar::ALL_SCOPES);
        Setting::put('own_calendar_on', false);
        $this->assertFalse($this->write()['ran']);
        (new WriteOwnCalendar('check'))->handle();
        $this->assertSame([], $g->requests);
        $this->assertSame('Switched off: Expend doesn’t write its calendar. Anything it wrote stays in Google.', OwnCalendarWriter::status());
        $this->artisan('ledger:own-calendar')->expectsOutputToContain('Expend’s own calendar is switched off.')->assertSuccessful();
        Queue::assertNotPushed(WriteOwnCalendar::class);
        $this->assertSame(0, AuditEvent::query()->where('action', 'like', 'calendar.own_%')->count());
    }

    public function test_56_google_taking_the_permission_back_mid_run_stops_and_says_so(): void
    {
        $g = FakeCalendar::install();
        $this->job('Acme Awards rig', ['2026-12-03']);
        $this->write();
        $this->later();
        $this->job('Acme Expo', ['2026-12-12']);
        $g->failPart('Acme Expo', 403, 'insufficientPermissions');

        $result = $this->write();

        $this->assertSame(OwnCalendarWriter::STOPPED, $result['message']);
        $this->assertNotContains(CalendarApi::OWN, (array) Setting::get('google_scopes'));
        $this->assertFalse(CalendarApi::canOwn());
        $this->assertSame(OwnCalendarWriter::NOT_ALLOWED, OwnCalendarWriter::status());
        $this->assertTrue(CalendarApi::canRead(), 'Reading your calendars is untouched');
    }

    public function test_56_the_daily_check_is_only_queued_on_reads(): void
    {
        $g = FakeCalendar::install();
        $this->artisan('ledger:own-calendar', ['--check' => true])->expectsOutputToContain('Check of Expend’s calendar queued.')->assertSuccessful();
        $this->artisan('ledger:own-calendar')->expectsOutputToContain('Writing Expend’s calendar queued.')->assertSuccessful();
        $this->assertSame([], $g->requests, 'No Google request from the scheduler');
        Queue::assertPushedOn('reads', WriteOwnCalendar::class, fn (WriteOwnCalendar $job) => $job->trigger === 'check' && $job->uniqueId() === 'own-calendar-check');
        Queue::assertPushedOn('reads', WriteOwnCalendar::class, fn (WriteOwnCalendar $job) => $job->trigger === 'schedule' && $job->uniqueId() === 'own-calendar');
        $job = new WriteOwnCalendar;
        $this->assertSame([1, 120], [$job->tries, $job->timeout]);

        SyncCalendar::after('api');
        Queue::assertPushed(WriteOwnCalendar::class, 2); // the run after a read waits behind the one already queued (unique)
    }

    // 57
    public function test_57_the_reader_never_stores_expends_events_and_the_job_finder_never_sees_them(): void
    {
        $g = FakeCalendar::install();
        $this->job('Acme Awards rig', ['2026-12-03']);
        $this->write();
        $own = $this->own();
        $this->assertArrayHasKey($own, $g->calendars, 'Expend’s calendar is in your list');
        // You copied one of Expend's events into your main calendar.
        $copy = $this->events($g)['Acme Awards rig'];
        $g->event(self::ME, ['id' => 'copy1'] + array_diff_key($copy, ['id' => 1, 'iCalUID' => 1, 'etag' => 1, 'updated' => 1]));

        $read = (new CalendarReader)->run('schedule', CalendarReader::BUDGET);

        $this->assertTrue($read['ok'], (string) $read['message']);
        $this->assertSame(0, CalendarSource::query()->where('google_calendar_id', $own)->count());
        $this->assertSame(0, CalendarEvent::query()->count());
        $this->assertSame([], array_values(array_filter($g->requestsTo('events'), fn ($r) => str_contains($r['path'], $own))), 'Never read');
        $this->artisan('ledger:find-jobs', ['--no-ai' => true])->assertSuccessful();
        $this->assertSame(0, JobCandidate::query()->count());
    }

    // 58
    public function test_58_calendar_api_refuses_to_write_to_any_other_calendar(): void
    {
        $g = FakeCalendar::install();
        $g->calendar('crew@group.calendar.google.com', 'Crew', false, 'owner');
        $refused = function (callable $write): void {
            try {
                $write();
                $this->fail('Refused');
            } catch (LogicException $e) {
                $this->assertSame('Expend writes only to its own calendar.', $e->getMessage());
            }
        };
        // Before Expend has a calendar: nothing at all.
        foreach ([self::ME, 'crew@group.calendar.google.com'] as $id) {
            $refused(fn () => CalendarApi::writePart('a', $id, 'POST', null, ['summary' => 'x']));
            $refused(fn () => CalendarApi::batch($id, []));
            $refused(fn () => CalendarApi::ownEvents($id));
            $refused(fn () => CalendarApi::deleteOwnCalendar($id));
        }
        // With Expend's own: every other id still refused.
        Setting::put('own_calendar_id', 'expend1@group.calendar.google.com');
        foreach ([self::ME, 'crew@group.calendar.google.com', 'primary'] as $id) {
            $refused(fn () => CalendarApi::writePart('a', $id, 'PUT', 'abc', ['summary' => 'x']));
            $refused(fn () => CalendarApi::ownEvents($id));
            $refused(fn () => CalendarApi::deleteOwnCalendar($id));
        }
        // Even if the setting were changed to your main calendar, or anything Expend didn't make.
        foreach ([self::ME, 'primary', 'alex@example.test'] as $id) {
            Setting::put('own_calendar_id', $id);
            $refused(fn () => CalendarApi::writePart('a', $id, 'POST', null, ['summary' => 'x']));
            $refused(fn () => CalendarApi::batch($id, []));
            $refused(fn () => CalendarApi::deleteOwnCalendar($id));
        }
        $this->assertSame([], $g->requests);
        $this->assertSame([], $g->writes);
    }

    // 59
    public function test_59_events_already_in_the_calendar_are_taken_back_by_their_mark_with_no_duplicates(): void
    {
        $g = FakeCalendar::install();
        $own = 'expend1@group.calendar.google.com';
        $g->calendar($own, 'Expend', false, 'owner');
        Setting::put('own_calendar_id', $own);
        $rig = 'job:'.$this->job('Acme Awards rig', ['2026-12-03'])->id.':2026-12-03';
        $expo = 'job:'.$this->job('Acme Expo', ['2026-12-12'])->id.':2026-12-12';
        $gala = 'job:'.$this->job('Acme Gala', ['2026-12-20'])->id.':2026-12-20';
        $desired = (new OwnCalendarPlan)->desired();
        $payload = fn (string $ref) => OwnCalendarPlan::payload($own, $ref, $desired[$ref]);
        // As Expend wrote them before its records were lost (a restored backup): one the same, one out of date, one
        // under an id from before, and a copy of the first. Plus an entry you added to Expend's calendar yourself.
        foreach (array_keys($desired) as $ref) {
            if (! str_starts_with($ref, 'job:')) {
                $g->event($own, $payload($ref));
            }
        }
        $g->event($own, $payload($rig));
        $g->event($own, ['summary' => 'Acme Expo (old)'] + $payload($expo));
        $g->event($own, ['id' => 'oldid3'] + $payload($gala));
        $g->event($own, ['id' => 'copyid1'] + $payload($rig));
        $g->allDay($own, 'Dentist', '2026-12-04');

        $result = $this->write();

        $this->assertTrue($result['ok'], (string) $result['message']);
        $this->assertSame([], array_values(array_filter($g->writes, fn ($w) => $w['path'] === 'calendars')), 'No new calendar');
        $list = $g->requestsTo('events');
        $this->assertSame('expend=1', $list[0]['query']['privateExtendedProperty']);
        $this->assertSame('calendars/'.$own.'/events', $list[0]['path']);
        $writes = array_map(fn ($w) => $w['method'].' '.basename($w['path']), $this->parts($g));
        $this->assertEqualsCanonicalizing([
            'PUT '.$payload($expo)['id'],
            'DELETE oldid3',
            'DELETE copyid1',
            'POST events',
        ], $writes);
        $refs = [];
        foreach ($g->calendars[$own]['items'] as $item) {
            if (($item['status'] ?? '') !== 'cancelled' && isset($item['extendedProperties']['private']['expend_ref'])) {
                $refs[] = $item['extendedProperties']['private']['expend_ref'];
                $this->assertSame(OwnCalendarPlan::eventId($own, $item['extendedProperties']['private']['expend_ref']), $item['id']);
            }
        }
        $this->assertEqualsCanonicalizing(array_keys($desired), $refs, 'Each once, under its fixed id');
        $this->assertArrayHasKey('Dentist', $this->events($g), 'Your own entry is left alone');
        $this->assertSame(count($desired), OwnCalendarEvent::query()->where('status', 'written')->count());

        // Later, the daily check: you changed one in Google and deleted another; both are written back as Expend had them.
        $this->later();
        $awards = $payload($rig)['id'];
        $g->change($own, $awards, ['summary' => 'Acme Awards rig (moved?)', 'reminders' => ['useDefault' => true]]);
        $g->cancel($own, $payload($expo)['id']);
        $calls = count($g->requests);
        $this->write();
        $this->assertSame($calls, count($g->requests), 'An ordinary run doesn’t look');
        $check = $this->write('check');
        $this->assertSame(1, $check['updated']);
        $this->assertSame(1, $check['inserted']);
        $events = $this->events($g);
        $this->assertSame(['useDefault' => false, 'overrides' => []], $events['Acme Awards rig']['reminders']);
        $this->assertArrayHasKey('Acme Expo', $events);
        $this->assertArrayNotHasKey('Acme Awards rig (moved?)', $events);
    }

    public function test_59_another_google_account_gets_its_own_new_calendar(): void
    {
        $g = FakeCalendar::install();
        $ref = 'job:'.$this->job('Acme Awards rig', ['2026-12-03'])->id.':2026-12-03';
        $this->write();
        $first = $this->own();

        $g->dropCalendar(self::ME);
        $g->calendar('jo@example.test', 'jo@example.test', true);
        $g->signInWith([CalendarApi::EVENTS, CalendarApi::LIST, CalendarApi::OWN]); // the account comes from Jo's main calendar
        $this->assertSame('jo@example.test', GoogleAuth::complete('code', 'verifier'));
        $this->assertNull(Setting::get('own_calendar_id'));
        $this->assertTrue(Setting::get('own_calendar_on'));
        $g->away($first); // the first account's calendar isn't in Jo's list

        $this->later();
        $result = $this->write();

        $this->assertSame(2, count(array_filter($g->writes, fn ($w) => $w['path'] === 'calendars')));
        $this->assertNotSame($first, $this->own());
        $this->assertSame($result['inserted'], OwnCalendarEvent::query()->where('calendar_id', $this->own())->count());
        $this->assertSame(0, OwnCalendarEvent::query()->where('calendar_id', $first)->count());
        $this->assertNotSame(OwnCalendarPlan::eventId($first, $ref), OwnCalendarPlan::eventId($this->own(), $ref));
        $this->assertContains('Acme Awards rig', array_column($g->calendars[$first]['items'], 'summary'), 'The old account’s calendar is left as it was');
    }

    public function test_the_remove_button_deletes_only_expends_calendar_and_switches_off(): void
    {
        $g = FakeCalendar::install();
        $this->job('Acme Awards rig', ['2026-12-03']);
        $this->write();
        $own = $this->own();

        $this->assertSame('Removed the Expend calendar from Google.', OwnCalendarWriter::remove());

        $this->assertSame(['DELETE', 'calendars/'.$own], [end($g->writes)['method'], end($g->writes)['path']]);
        $this->assertArrayNotHasKey($own, $g->calendars);
        $this->assertArrayHasKey(self::ME, $g->calendars, 'Your calendar untouched');
        $this->assertFalse(Setting::get('own_calendar_on'));
        $this->assertNull(Setting::get('own_calendar_id'));
        $this->assertSame(0, OwnCalendarEvent::query()->count());
        $this->assertSame(['calendar' => $own], AuditEvent::query()->where('action', 'calendar.own_deleted')->sole()->before);
        $this->assertSame(OwnCalendarWriter::REMOVED_BY_YOU, OwnCalendarWriter::status(), 'Not "anything it wrote stays in Google": it was deleted');
    }

    // 59: the answer to "make it" lost on the way back
    public function test_59_a_lost_answer_to_making_the_calendar_finds_it_next_run_and_never_makes_a_second(): void
    {
        $g = FakeCalendar::install();
        $this->job('Acme Awards rig', ['2026-12-03']);
        $g->before = function ($request, $path) use ($g) {
            if ($path === 'calendars' && $request->method() === 'POST' && ! $g->down) {
                // Google makes it, then the answer is lost on the way back.
                $g->calendar('expend-lost@group.calendar.google.com', 'Expend', false, 'owner', ['description' => OwnCalendarWriter::DESCRIPTION]);
                $g->down = true;
            }
        };
        $first = $this->write();
        $this->assertFalse($first['ok']);
        $this->assertSame(OwnCalendarWriter::NO_ANSWER, $first['message']);
        $this->assertNull(Setting::get('own_calendar_id'));
        $made = array_keys(array_filter($g->calendars, fn ($c) => $c['entry']['summary'] === 'Expend'));
        $this->assertCount(1, $made, 'Google made it');

        $g->before = null;
        $g->down = false;
        $this->later();
        $result = $this->write();

        $this->assertTrue($result['ok'], (string) $result['message']);
        $this->assertSame($made, array_keys(array_filter($g->calendars, fn ($c) => $c['entry']['summary'] === 'Expend')), 'Still one Expend calendar');
        $this->assertSame($made[0], $this->own());
        $this->assertCount(1, array_filter($g->calls, fn ($c) => $c === 'POST calendars'), 'Asked to make it once');
        $this->assertArrayHasKey('Acme Awards rig', $this->events($g));
        $this->assertSame(['calendar' => $made[0], 'name' => 'Expend'], collect(AuditEvent::query()->where('action', 'calendar.own_found')->sole()->after)->sortKeys()->all());
        $this->assertSame([mb_strtolower(self::ME) => $made[0]], Setting::get('own_calendar_ids'));
    }

    // 59: account A, then B, then A again
    public function test_59_back_to_the_first_account_takes_its_calendar_back_and_never_makes_a_second(): void
    {
        $g = FakeCalendar::install();
        $rig = $this->job('Acme Awards rig', ['2026-12-03']);
        $this->write();
        $inA = $this->own();

        // To Jo's account: A's calendar stays in A.
        $g->dropCalendar(self::ME)->away($inA);
        $g->calendar('jo@example.test', 'jo@example.test', true);
        $g->signInWith([CalendarApi::EVENTS, CalendarApi::LIST, CalendarApi::OWN]);
        $this->assertSame('jo@example.test', GoogleAuth::complete('code', 'verifier'));
        $this->later();
        $this->write();
        $inB = $this->own();
        $this->assertNotSame($inA, $inB);

        // Meanwhile the job moved: A's calendar still says 3 Dec.
        $rig->update(['starts_on' => '2026-12-05', 'ends_on' => '2026-12-05']);

        // Back to A: Jo's calendar stays in Jo's account.
        $g->dropCalendar('jo@example.test')->away($inB)->away($inA, false);
        $g->calendar(self::ME, self::ME, true);
        $this->assertSame(self::ME, GoogleAuth::complete('code', 'verifier'));
        $this->assertSame($inA, Setting::get('own_calendar_id'), 'A’s own calendar again');
        $this->later();
        $result = $this->write();

        $this->assertTrue($result['ok'], (string) $result['message']);
        $this->assertSame($inA, $this->own());
        $this->assertCount(2, array_filter($g->writes, fn ($w) => $w['path'] === 'calendars'), 'One made in each account, none more');
        $events = $this->events($g);
        $this->assertSame(['date' => '2026-12-05'], $events['Acme Awards rig']['start'], 'Brought up to date');
        $this->assertCount(1, array_filter($g->calendars[$inA]['items'], fn ($i) => ($i['summary'] ?? '') === 'Acme Awards rig' && ($i['status'] ?? '') !== 'cancelled'));
        $this->assertSame([mb_strtolower(self::ME) => $inA, 'jo@example.test' => $inB], Setting::get('own_calendar_ids'));
        $this->assertTrue(AuditEvent::query()->where('action', 'calendar.account_changed')->orderByDesc('id')->first()->after['own_calendar_back']);
    }

    // 59 and 6.2: an Expend calendar is never offered as a calendar to read
    public function test_59_an_expend_calendar_from_before_is_never_a_calendar_to_read(): void
    {
        $g = FakeCalendar::install();
        $g->calendar('expend-old@group.calendar.google.com', 'Expend', false, 'owner', ['description' => OwnCalendarWriter::DESCRIPTION]);
        $g->calendar('crew@group.calendar.google.com', 'Crew', false, 'writer');

        (new CalendarReader)->run('button', 20);

        // In any order: SQLite and MariaDB sort names differently ('Crew' and 'alex@…').
        $this->assertEqualsCanonicalizing(['Crew', self::ME], CalendarSource::query()->api()->pluck('name')->all());
    }

    // 60: Remove, then the words under the switch
    public function test_after_removing_the_calendar_the_line_says_it_was_removed(): void
    {
        FakeCalendar::install();
        $this->job('Acme Awards rig', ['2026-12-03']);
        $this->write();
        OwnCalendarWriter::remove();

        $this->assertSame(OwnCalendarWriter::REMOVED_BY_YOU, OwnCalendarWriter::status());
        $this->assertStringNotContainsString('stays in Google', OwnCalendarWriter::status());
        $this->assertSame([], Setting::get('own_calendar_ids'), 'Forgotten: a new one is made if you switch it on');

        // Switched on again: a new one is made (the toast said so).
        Setting::put('own_calendar_on', true);
        Setting::put('own_calendar_result', null);
        $this->assertSame('Expend makes its calendar in Google within the next 15 minutes.', OwnCalendarWriter::status());
    }

    // 60: switched off and on again with the calendar still there
    public function test_switching_back_on_says_it_brings_the_calendar_up_to_date(): void
    {
        FakeCalendar::install();
        $this->job('Acme Awards rig', ['2026-12-03']);
        $this->write();
        Setting::put('own_calendar_on', false);
        $this->assertSame('Switched off: Expend doesn’t write its calendar. Anything it wrote stays in Google.', OwnCalendarWriter::status());

        $this->actingAs(User::factory()->create(['name' => 'Alex Smith']))
            ->from('/settings/integrations')->put('/settings/integrations/calendar', ['own_calendar_on' => true])
            ->assertSessionHas('success', 'On: Expend brings its calendar up to date within the next few minutes.');
        $this->assertSame('Expend brings its calendar up to date within the next few minutes.', OwnCalendarWriter::status());
    }
}
