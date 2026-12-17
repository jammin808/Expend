<?php

namespace Tests\Feature\MailCalendar;

use App\Domain\Gmail\GmailChangeCheck;
use App\Domain\Gmail\GmailHealth;
use App\Domain\Gmail\GmailScanner;
use App\Domain\Google\GmailQuota;
use App\Domain\Google\GoogleAuth;
use App\Domain\Google\GoogleError;
use App\Domain\Invoices\InvoiceEmails;
use App\Domain\Jobs\JobGatherer;
use App\Domain\Jobs\PoRequests;
use App\Jobs\GatherFromGmail;
use App\Models\Client;
use App\Models\MailCheck;
use App\Models\PoRequest;
use App\Models\Setting;
use App\Models\User;
use App\Models\WorkJob;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use RuntimeException;
use Tests\Feature\Invoices\FakeGmail;
use Tests\TestCase;

/**
 * Stage M (second round): Gmail's quota. Each run keeps to its share of the 6,000 units a minute Gmail allows one user
 * (the check 3,500, a PO search 2,000) and leaves the rest for the next run; Gmail asking Expend to slow down (a rate
 * limit, or the day's quota: 403 dailyLimitExceeded) is never "can't see your Gmail", and stops the run's later Gmail
 * steps. Settings' check line says what went wrong in plain words, never a step's code name or a code's own text.
 */
class GmailQuotaTest extends TestCase
{
    use RefreshDatabase;

    private FakeGmail $gmail;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake(['api.telegram.org/*' => fn () => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);
        Sleep::fake();
        Queue::fake();
        $this->travelTo(CarbonImmutable::parse('2027-03-12 10:11:00', 'Europe/London'));
        $this->gmail = FakeGmail::install();
        Setting::put('telegram_bot_token', '123:abc');
        Setting::put('telegram_chat_id', '42');
        Setting::put('po_found_seeded', true);
        Setting::put('google_client_id', 'abc.apps.googleusercontent.com');
        Setting::put('google_client_secret', 'secret');
    }

    private function check(): MailCheck
    {
        return app(GmailChangeCheck::class)->run('hourly', 0);
    }

    /** A PO request waiting in your Gmail drafts (the check looks at it each hour). */
    private function poRequest(): PoRequest
    {
        $acme = Client::query()->create(['name' => 'Acme Events', 'billing_email' => 'accounts@acme-events.example.test']);
        $job = WorkJob::query()->create(['title' => 'Spring Gala', 'client_id' => $acme->id, 'starts_on' => '2027-04-02', 'ends_on' => '2027-04-02', 'status' => 'booked']);

        return PoRequest::query()->create(['work_job_id' => $job->id, 'to_address' => 'producer@acme-events.example.test', 'subject' => 'PO for Spring Gala',
            'status' => 'drafted', 'gmail_draft_id' => 'r1', 'draft_message_id' => 'm1', 'drafted_at' => now()->subDay()]);
    }

    /** @return list<string> the Telegram messages sent */
    private function telegram(): array
    {
        return Http::recorded(fn (Request $r) => str_contains($r->url(), 'api.telegram.org'))->map(fn ($pair) => (string) ($pair[0]->data()['text'] ?? ''))->values()->all();
    }

    public function test_the_first_look_back_keeps_to_the_checks_share_and_carries_on_in_the_next_runs(): void
    {
        for ($i = 1; $i <= 300; $i++) {
            $this->gmail->arrive("Shop {$i} <news{$i}@shop{$i}.example.test>", 'Offer '.$i, ['at' => now()->subHours($i)->timestamp]);
        }

        $seen = 0;
        for ($run = 1; $run <= 8 && Setting::get('gmail_history_id') === null; $run++) {
            $this->gmail->calls = [];
            $row = $this->check();
            $this->assertLessThanOrEqual(GmailQuota::CHECK_UNITS, $this->gmail->units(), 'Run '.$run);
            $this->assertNotSame('failed', $row->status);
            $seen += $row->seen;
            $this->travel(GmailChangeCheck::FOLLOW_UP_DELAY)->seconds();
        }

        $this->assertGreaterThan(2, $run - 1, 'It took more than one run');
        $this->assertNotNull(Setting::get('gmail_history_id'), 'The look-back finished');
        $this->assertSame(300, $seen, 'Every email looked at once, none lost between runs');
    }

    // Third round: a job's search, the hourly check and a Check now that meet inside one minute keep together under
    // Gmail's 6,000 units (each run takes no more than what the runs of the last minute left), and a run a minute later
    // has its whole share again.
    public function test_runs_that_meet_in_one_minute_keep_together_under_gmails_limit(): void
    {
        for ($i = 1; $i <= 40; $i++) {
            $this->gmail->arrive('Acme Producer <producer@acme-events.example.test>', 'Spring Gala update '.$i, ['at' => now()->subHours($i)->timestamp + 30,
                'text' => "Hi Alex,\n\nUpdated running order for the Spring Gala on 2 April attached.\n\nSam", 'files' => ['running-order-'.$i.'.pdf' => '%PDF-1.4 RO '.$i]]);
        }
        for ($i = 1; $i <= 300; $i++) {
            $this->gmail->arrive("Shop {$i} <news{$i}@shop{$i}.example.test>", 'Offer '.$i, ['at' => now()->subHours($i)->timestamp, 'files' => ['brochure-'.$i.'.pdf' => 'x']]);
        }
        $acme = Client::query()->create(['name' => 'Acme Events', 'billing_email' => 'accounts@acme-events.example.test']);
        $job = WorkJob::query()->create(['title' => 'Spring Gala', 'client_id' => $acme->id, 'starts_on' => '2027-04-02', 'ends_on' => '2027-04-02', 'status' => 'booked', 'po_number' => 'PO 4471']);

        // 10:11:00 you edit the job (its search runs), 10:11:05 the hourly check, 10:11:25 your Check now.
        $this->gmail->calls = [];
        (new GatherFromGmail($job->id))->handle(app(GmailScanner::class), app(JobGatherer::class));
        $search = $this->gmail->units();
        $this->assertGreaterThan(1000, $search);
        $this->travel(5)->seconds();
        $this->check();
        $this->assertSame($this->gmail->units(), GmailQuota::lastMinute(), 'Each run counts what it spent');
        $this->travel(20)->seconds();
        app(GmailChangeCheck::class)->run('button', 0);
        $this->assertLessThanOrEqual(GmailQuota::PER_USER_PER_MINUTE, $this->gmail->units(), 'Inside one minute');

        // A minute after the last run, the next has its whole share again.
        $this->travel(61)->seconds();
        $this->assertSame(0, GmailQuota::lastMinute());
        $this->assertSame(GmailQuota::CHECK_UNITS, GoogleAuth::within(now()->addSeconds(50), fn () => GoogleAuth::unitsLeft(), GmailQuota::CHECK_UNITS));
        $held = GmailQuota::hold(5000);
        $this->assertSame(1000, GoogleAuth::within(now()->addSeconds(50), fn () => GoogleAuth::unitsLeft(), GmailQuota::CHECK_UNITS), 'A run still going holds its share');
        GmailQuota::spent($held, 200);
        $this->assertSame(200, GmailQuota::lastMinute());
    }

    public function test_the_days_quota_used_up_is_slow_down_never_cant_see(): void
    {
        Setting::put('gmail_history_id', (string) $this->gmail->historyId);
        $this->gmail->arrive('Acme Producer <producer@acme-events.example.test>', 'PO 4471 for the arena');
        $cursor = Setting::get('gmail_history_id');
        $this->gmail->failNext(403, 'history', 1, 'dailyLimitExceeded');

        $run = $this->check();

        $this->assertSame(['partial', 'Gmail asked Expend to slow down'], [$run->status, $run->error]);
        $this->assertNull(InvoiceEmails::cantSee(), 'Not "can’t see your Gmail"');
        $this->assertNull(GmailHealth::state());
        $this->assertSame([], $this->telegram(), 'No message about it');
        $this->assertCount(1, $this->gmail->callsTo('history'), 'Not tried again in the same run: the day’s quota won’t come back in seconds');
        $this->assertSame($cursor, Setting::get('gmail_history_id'));

        // The next run reads it.
        $this->travel(1)->hours();
        $this->assertSame(['done', 1], [($next = $this->check())->status, $next->kept]);
    }

    public function test_slow_down_stops_the_later_gmail_steps_and_the_check_line_says_so_plainly(): void
    {
        $this->poRequest();
        Setting::put('gmail_history_id', (string) $this->gmail->historyId);
        // Gmail is busy: the change log is refused (each retry too), and so would be the PO request's draft.
        $this->gmail->failNext(429, 'history', 3)->failNext(503, 'drafts/', 3);

        $run = $this->check();

        $this->assertSame(['partial', 'Gmail asked Expend to slow down'], [$run->status, $run->error]);
        $this->assertSame([], $this->gmail->callsTo('drafts/'), 'The PO request waits for the next run');
        $this->assertSame([], $this->gmail->callsTo('labels'), 'So does the Needs you label');
        $this->assertSame(['drafted'], PoRequest::query()->pluck('status')->all());

        $this->actingAs(User::factory()->create());
        $last = $this->get('/settings/integrations')->viewData('page')['props']['gmail']['check']['last'];
        $this->assertSame('Gmail asked Expend to slow down', $last['error']);
    }

    public function test_a_later_step_gmail_fails_is_named_in_plain_words(): void
    {
        $this->poRequest();
        Setting::put('gmail_history_id', (string) $this->gmail->historyId);
        $this->gmail->failNext(503, 'drafts/', 3);

        $run = $this->check();

        $this->assertSame(['partial', 'Gmail had a problem at its end (PO request drafts)'], [$run->status, $run->error]);
        $this->assertDoesNotMatchRegularExpression('/\b(po_requests|needs_you|conversations|mail_events|po_searches|po_found|reads)\b/', (string) $run->error);
    }

    // Third round: one Gmail outage reads once on the card, not once for the check and again for a later step; a later
    // step stopped on its own is still named.
    public function test_one_gmail_outage_reads_once(): void
    {
        $this->poRequest();
        Setting::put('gmail_history_id', (string) $this->gmail->historyId);
        $this->gmail->arrive('Sam Producer <producer@acme-events.example.test>', 'Re: PO for Spring Gala');
        $this->gmail->status = 503;

        $run = $this->check();

        $this->assertSame('Gmail had a problem at its end', $run->error);

        $this->gmail->status = null;
        $this->gmail->failNext(503, 'drafts/', 3);
        $this->travel(1)->hours();
        $this->assertSame('Gmail had a problem at its end (PO request drafts)', $this->check()->error);
    }

    public function test_a_later_step_failing_on_its_own_never_shows_a_codes_text(): void
    {
        Setting::put('gmail_history_id', (string) $this->gmail->historyId);
        // The PO request check breaks on its own (a database fault, say).
        $this->app->instance(PoRequests::class, new class
        {
            public function checkAll(): int
            {
                throw new RuntimeException('SQLSTATE[HY000]: General error: 1 no such table: po_requests');
            }
        });

        $run = $this->check();

        $this->assertSame('Expend hit a problem of its own (PO request drafts)', $run->error);
        $this->assertStringNotContainsString('SQLSTATE', (string) $run->error);
    }

    public function test_the_words_for_each_kind_of_failure(): void
    {
        $this->assertSame('Gmail didn’t answer', GmailChangeCheck::words(new ConnectionException('cURL error 28')));
        $this->assertSame('Gmail asked Expend to slow down', GmailChangeCheck::words(new GoogleError('Daily Limit Exceeded', 403, 'dailyLimitExceeded', true)));
        $this->assertSame('Gmail had a problem at its end', GmailChangeCheck::words(new GoogleError('Backend Error', 503, 'backendError')));
        $this->assertSame('Expend hit a problem of its own', GmailChangeCheck::words(new RuntimeException('SQLSTATE[23000]: Integrity constraint violation')));
    }

    public function test_quota_refusals_are_rate_limits_and_never_waited_for(): void
    {
        foreach (['dailyLimitExceeded', 'quotaExceeded'] as $reason) {
            $this->gmail->failNext(403, 'profile', 1, $reason);
            try {
                GoogleAuth::request('GET', 'https://gmail.googleapis.com/gmail/v1/users/me/profile');
                $this->fail('Refused: '.$reason);
            } catch (GoogleError $e) {
                $this->assertTrue($e->rateLimited, $reason);
                $this->assertTrue(InvoiceEmails::transient($e));
                $this->assertFalse(InvoiceEmails::isBlind($e));
            }
        }
        Sleep::assertNeverSlept();

        // A per-minute limit is waited for and tried again.
        $this->gmail->failNext(403, 'profile', 1, 'userRateLimitExceeded');
        $this->assertSame(200, GoogleAuth::request('GET', 'https://gmail.googleapis.com/gmail/v1/users/me/profile')->status());
    }
}
