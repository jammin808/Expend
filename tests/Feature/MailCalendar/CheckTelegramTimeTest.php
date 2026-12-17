<?php

namespace Tests\Feature\MailCalendar;

use App\Domain\Gmail\GmailChangeCheck;
use App\Domain\Invoices\InvoiceEmails;
use App\Domain\Telegram\Telegram;
use App\Jobs\CheckGmail;
use App\Models\Client;
use App\Models\Document;
use App\Models\Setting;
use App\Models\WorkJob;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Tests\Feature\Invoices\FakeGmail;
use Tests\TestCase;

/**
 * Stage M (second round, F7): the hourly check's own Telegram messages ("PO found", and the once-only "can't see your
 * Gmail") are kept to the run's 50 seconds as its Gmail calls are (Telegram::within): each waits at most the time left,
 * none is sent with under 6 seconds left, and one not sent is told by the next run. A slow Telegram never runs the job
 * past its 90-second timeout.
 */
class CheckTelegramTimeTest extends TestCase
{
    use RefreshDatabase;

    private FakeGmail $gmail;

    private int $n = 0;

    /** How long Telegram takes to answer (seconds); a call whose timeout is shorter waits it out and gets no answer. */
    private int $telegramTakes = 0;

    /** @var list<?int> the timeout each Telegram call was given */
    private array $timeouts = [];

    /** @var list<string> the texts Telegram took */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Sleep::fake();
        Queue::fake(); // the PO searches the check queues aren't run here
        $this->travelTo(CarbonImmutable::parse('2027-03-12 10:11:00', 'Europe/London'));
        Http::fake(['api.telegram.org/*' => function (Request $r, array $options) {
            $limit = isset($options['timeout']) ? (int) $options['timeout'] : null;
            $this->timeouts[] = $limit;
            if ($limit !== null && $this->telegramTakes > $limit) {
                Carbon::setTestNow(Carbon::now()->addSeconds($limit));

                return Http::failedConnection();
            }
            Carbon::setTestNow(Carbon::now()->addSeconds($this->telegramTakes));
            $this->sent[] = (string) ($r->data()['text'] ?? '');

            return Http::response(['ok' => true, 'result' => ['message_id' => count($this->sent)]]);
        }]);
        $this->gmail = FakeGmail::install();
        Setting::put('telegram_bot_token', '123:abc');
        Setting::put('telegram_chat_id', '42');
        Setting::put('telegram_buttons_on', true);
        Setting::put('po_found_seeded', true);
        Setting::put('google_client_id', 'abc.apps.googleusercontent.com');
        Setting::put('google_client_secret', 'secret');
    }

    /** Three jobs whose PO emails the rules linked: three "PO found" messages to send. */
    private function threePosFound(): void
    {
        $acme = Client::query()->create(['name' => 'Acme Events', 'billing_email' => 'accounts@acme-events.example.test']);
        foreach (['Arena load-in' => '4471', 'Spring Gala' => '4472', 'Awards night' => '4473'] as $title => $number) {
            $job = WorkJob::query()->create(['title' => $title, 'client_id' => $acme->id, 'starts_on' => '2027-03-20', 'ends_on' => '2027-03-20', 'status' => 'booked']);
            $n = ++$this->n;
            $email = Document::query()->create(['source' => 'gmail', 'original_name' => 'PO.eml', 'mime' => 'message/rfc822', 'sha256' => hash('sha256', 'e'.$n),
                'stored_path' => 'x/e'.$n, 'email_from' => 'Acme Events <accounts@acme-events.example.test>', 'email_subject' => 'Purchase order',
                'received_at' => '2027-03-01 09:00:00', 'text' => "Please find PO {$number} attached.", 'kind' => 'email', 'status' => 'extracted',
                'work_job_id' => $job->id, 'job_linked_by' => 'rules']);
            Document::query()->create(['parent_id' => $email->id, 'source' => 'gmail', 'original_name' => 'PO '.$number.'.pdf', 'mime' => 'application/pdf',
                'sha256' => hash('sha256', 'p'.$n), 'stored_path' => 'x/p'.$n, 'received_at' => '2027-03-01 09:00:00', 'text' => "PURCHASE ORDER\nPO number: {$number}",
                'kind' => 'po', 'status' => 'extracted', 'extraction' => ['po' => ['po_number' => $number, 'lines' => []]], 'work_job_id' => $job->id, 'job_linked_by' => 'rules']);
        }
        Setting::put('gmail_history_id', (string) $this->gmail->historyId);
    }

    /** Gmail answers, slowly: reading the change log takes $seconds. */
    private function slowHistory(int $seconds): void
    {
        $this->gmail->before = function (Request $request, string $path) use ($seconds) {
            if ($path === 'history') {
                $this->travel($seconds)->seconds();
            }
        };
    }

    private function took(callable $run): int
    {
        $started = CarbonImmutable::now();
        $run();

        return (int) $started->diffInSeconds(CarbonImmutable::now());
    }

    /** @return list<string> the "PO found" texts Telegram took */
    private function poFound(): array
    {
        return array_values(array_filter($this->sent, fn (string $t) => str_contains($t, 'PO')));
    }

    public function test_telegram_not_answering_keeps_the_check_within_its_fifty_seconds_and_the_next_run_tells_it(): void
    {
        $this->threePosFound();
        $this->slowHistory(40);
        $this->telegramTakes = 600; // never answers

        $took = $this->took(fn () => app(GmailChangeCheck::class)->run('hourly', 0));

        $this->assertLessThanOrEqual(GmailChangeCheck::DEADLINE_SECONDS, $took);
        $this->assertLessThan((new CheckGmail)->timeout, $took);
        $this->assertNotEmpty($this->timeouts, 'It tried');
        $this->assertLessThanOrEqual(9, max($this->timeouts), 'No call waits past the run’s end');
        $this->assertSame([], $this->poFound());

        // The next hour Telegram answers: the three are told then, not lost.
        $this->travel(1)->hours();
        $this->gmail->before = null;
        $this->telegramTakes = 0;
        app(GmailChangeCheck::class)->run('hourly', 0);
        $this->assertCount(3, $this->poFound());
    }

    public function test_a_slow_telegram_sends_what_fits_and_leaves_the_rest_for_the_next_run(): void
    {
        $this->threePosFound();
        $this->slowHistory(30);
        $this->telegramTakes = 9; // answers in 9 seconds

        $took = $this->took(fn () => app(GmailChangeCheck::class)->run('hourly', 0));

        $this->assertLessThanOrEqual(GmailChangeCheck::DEADLINE_SECONDS, $took);
        $this->assertCount(2, $this->poFound(), 'Two fit in the 50 seconds (at 30 s and 39 s); the third would end past it');

        $this->travel(1)->hours();
        $this->gmail->before = null;
        $this->telegramTakes = 0;
        app(GmailChangeCheck::class)->run('hourly', 0);
        $this->assertCount(3, $this->poFound(), 'Each told once in all');
    }

    public function test_cant_see_gmail_is_told_only_with_time_left_and_otherwise_later(): void
    {
        Setting::put('gmail_history_id', (string) $this->gmail->historyId);
        // Gmail turns Expend away, 46 seconds into the run.
        $this->gmail->before = function (Request $request, string $path) {
            if ($path === 'history') {
                $this->travel(46)->seconds();
            }
        };
        $this->gmail->failNext(403, 'history');

        $took = $this->took(fn () => app(GmailChangeCheck::class)->run('hourly', 0));

        $this->assertLessThanOrEqual(GmailChangeCheck::DEADLINE_SECONDS, $took);
        $this->assertNotNull(InvoiceEmails::cantSee());
        $this->assertFalse(InvoiceEmails::cantSee()['told'], 'Not told: too little time left');
        $this->assertSame([], $this->timeouts, 'Telegram wasn’t called with no time left');

        // The next hour, with time: told once.
        $this->travel(1)->hours();
        $this->gmail->before = null;
        $this->gmail->failNext(403, 'history');
        app(GmailChangeCheck::class)->run('hourly', 0);
        $this->assertCount(1, array_filter($this->sent, fn (string $t) => str_contains($t, 'can’t see your Gmail')));
        $this->assertTrue(InvoiceEmails::cantSee()['told']);
    }

    public function test_within_keeps_each_call_to_the_time_left(): void
    {
        Telegram::sendPlain('42', 'Outside a run');
        $this->assertSame([Telegram::TIMEOUT], $this->timeouts);

        Telegram::within(CarbonImmutable::now()->addSeconds(30), fn () => Telegram::sendPlain('42', 'Plenty of time'));
        Telegram::within(CarbonImmutable::now()->addSeconds(10), fn () => Telegram::sendPlain('42', 'Ten seconds left'));
        $this->assertSame([Telegram::TIMEOUT, Telegram::TIMEOUT, 9], $this->timeouts);

        // Under 6 seconds left: not sent, and nothing is asked of Telegram.
        $this->assertFalse(Telegram::within(CarbonImmutable::now()->addSeconds(5), fn () => Telegram::hasTime()));
        Telegram::within(CarbonImmutable::now()->addSeconds(5), fn () => Telegram::sendPlain('42', 'Too late'));
        $this->assertCount(3, $this->timeouts);
        $this->assertNotContains('Too late', $this->sent);

        // Nested: the nearer end wins, and it ends with the run.
        Telegram::within(CarbonImmutable::now()->addSeconds(40), fn () => Telegram::within(CarbonImmutable::now()->addSeconds(12), fn () => Telegram::sendPlain('42', 'Nested')));
        $this->assertSame(11, end($this->timeouts));
        $this->assertTrue(Telegram::hasTime());
    }
}
