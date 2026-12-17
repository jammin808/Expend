<?php

namespace Tests\Feature\MailCalendar;

use App\Domain\Jobs\PoFound;
use App\Domain\Telegram\Telegram;
use App\Domain\Todo\TodoActions;
use App\Models\Client;
use App\Models\Document;
use App\Models\Invoice;
use App\Models\Setting;
use App\Models\WorkJob;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Stage M, M6: "PO found", the one new Telegram message. Sent once per PO that Expend's own rules linked to a job, with
 * Open the job, and for a job that's done Check the invoice or Draft the invoice; never in the quiet hours, never for a
 * PO you linked yourself, and not for what was linked before the first sweep.
 */
class PoFoundTelegramTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<array> what Telegram was asked to do */
    private array $telegram = [];

    private Client $acme;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake(['api.telegram.org/*' => function (Request $r) {
            $this->telegram[] = ['method' => basename((string) parse_url($r->url(), PHP_URL_PATH))] + $r->data();

            return Http::response(['ok' => true, 'result' => ['message_id' => count($this->telegram)]]);
        }]);
        $this->travelTo(CarbonImmutable::parse('2027-03-12 10:00:00', 'Europe/London'));
        Setting::put('business_name', 'Alex Smith Sound');
        Setting::put('business_address', "1 High Street\nLeeds LS1 1AA");
        Setting::put('telegram_bot_token', '123:abc');
        Setting::put('telegram_chat_id', '42');
        Setting::put('telegram_webhook_secret', 'secret');
        Setting::put('telegram_buttons_on', true);
        Setting::put('po_found_seeded', true);
        $this->acme = Client::query()->create(['name' => 'Acme Events', 'billing_email' => 'accounts@acme-events.example.test']);
    }

    private function job(string $status = 'booked', array $extra = []): WorkJob
    {
        return WorkJob::query()->create($extra + ['title' => 'Arena load-in', 'client_id' => $this->acme->id, 'starts_on' => '2027-03-10', 'ends_on' => '2027-03-11',
            'fee_pence' => 45000, 'status' => $status]);
    }

    /** A kept email carrying a PO PDF, both linked to the job (by Expend's rules unless said). */
    private function poEmail(WorkJob $job, string $number = '4471', string $by = 'rules', string $at = '2027-03-01 09:00:00'): Document
    {
        $n = ++$this->n;
        $email = Document::query()->create(['source' => 'gmail', 'original_name' => 'PO.eml', 'mime' => 'message/rfc822', 'sha256' => hash('sha256', 'e'.$n),
            'stored_path' => 'x/e'.$n, 'email_from' => 'Acme Events <accounts@acme-events.example.test>', 'email_subject' => 'Purchase order for the arena',
            'received_at' => $at, 'text' => "Hi Alex,\n\nPlease find PO {$number} attached for the Arena load-in.\n\nAcme Events", 'kind' => 'email', 'status' => 'extracted',
            'work_job_id' => $job->id, 'job_linked_by' => $by]);
        Document::query()->create(['parent_id' => $email->id, 'source' => 'gmail', 'original_name' => 'PO '.$number.'.pdf', 'mime' => 'application/pdf',
            'sha256' => hash('sha256', 'p'.$n), 'stored_path' => 'x/p'.$n, 'received_at' => $at, 'text' => "PURCHASE ORDER\nPO number: {$number}\nArena load-in technician",
            'kind' => 'po', 'status' => 'extracted', 'extraction' => ['po' => ['po_number' => $number, 'lines' => []]], 'work_job_id' => $job->id, 'job_linked_by' => $by]);

        return $email;
    }

    /** @return list<array> the messages sent */
    private function sent(): array
    {
        return array_values(array_filter($this->telegram, fn (array $t) => $t['method'] === 'sendMessage'));
    }

    private function sweep(): int
    {
        return app(PoFound::class)->sweep();
    }

    // 29
    public function test_a_po_linked_by_the_rules_is_told_once_with_open_the_job(): void
    {
        $job = $this->job();
        $this->poEmail($job);

        $this->assertSame(1, $this->sweep());

        $message = collect($this->sent())->sole();
        $this->assertSame('42', (string) $message['chat_id']);
        $this->assertSame('PO 4471 found for Arena load-in', $message['text']);
        $this->assertStringNotContainsString('@', $message['text']);
        $this->assertDoesNotMatchRegularExpression('~https?://~', $message['text']);
        $this->assertSame([[['text' => 'Open the job', 'url' => url('/jobs/'.$job->id)]]], $message['reply_markup']['inline_keyboard']);
        $this->assertArrayHasKey($job->id.':po:4471', Setting::get('po_found_told'));
    }

    public function test_the_number_shown_is_the_jobs_own_or_one_in_the_text_and_the_title_is_cleaned(): void
    {
        // The job's own number wins.
        $typed = $this->job('booked', ['title' => 'Arena load-in', 'po_number' => 'PO-4471']);
        $this->poEmail($typed, '4471');
        // A number read only by the AI (not in the words) is never shown; an address in the title never goes.
        $read = $this->job('booked', ['title' => 'Stage crew for bookings@acme-events.example.test']);
        $email = $this->poEmail($read, '9900');
        $email->update(['text' => 'Hi Alex, the paperwork is attached.']);
        Document::query()->where('parent_id', $email->id)->update(['text' => 'A scan of the order']);

        $this->assertSame(2, $this->sweep());

        // A number typed with its own "PO" isn't given a second one.
        $this->assertSame(['PO-4471 found for Arena load-in', 'PO found for Stage crew for [email]'], array_column($this->sent(), 'text'));
    }

    public function test_a_po_number_with_its_own_po_is_not_doubled(): void
    {
        $this->assertSame(
            ['PO 4471', 'PO-4471', 'PO#4471', 'P.O. 4471', 'po 4471', 'PO4471', 'PO POL-12', 'PO A-77'],
            array_map(PoFound::label(...), ['4471', 'PO-4471', 'PO#4471', 'P.O. 4471', 'po 4471', 'PO4471', 'POL-12', 'A-77']),
        );
    }

    // 30
    public function test_a_done_job_offers_its_draft_or_a_one_tap_draft_and_an_invoiced_one_only_the_job(): void
    {
        $drafted = $this->job('done', ['title' => 'Arena load-in']);
        $draft = Invoice::query()->create(['number' => null, 'work_job_id' => $drafted->id, 'status' => 'draft', 'total_minor' => 45000]);
        $this->poEmail($drafted);
        $bare = $this->job('done', ['title' => 'Arena get-out']);
        $this->poEmail($bare, '5520');
        $invoiced = $this->job('done', ['title' => 'Arena show day']);
        Invoice::query()->create(['number' => 'INV-0007', 'work_job_id' => $invoiced->id, 'status' => 'issued', 'issued_at' => now(), 'total_minor' => 45000]);
        $this->poEmail($invoiced, '6630');

        $this->assertSame(3, $this->sweep());

        $byText = collect($this->sent())->keyBy('text');
        $this->assertSame([
            [['text' => 'Open the job', 'url' => url('/jobs/'.$drafted->id)]],
            [['text' => 'Check the invoice', 'url' => url('/invoices/'.$draft->id)]],
        ], $byText['PO 4471 found for Arena load-in']['reply_markup']['inline_keyboard']);
        $this->assertSame([[['text' => 'Open the job', 'url' => url('/jobs/'.$invoiced->id)]]], $byText['PO 6630 found for Arena show day']['reply_markup']['inline_keyboard']);

        $rows = $byText['PO 5520 found for Arena get-out']['reply_markup']['inline_keyboard'];
        $this->assertSame([['text' => 'Open the job', 'url' => url('/jobs/'.$bare->id)]], $rows[0]);
        $this->assertSame('Draft the invoice', $rows[1][0]['text']);
        $data = $rows[1][0]['callback_data'];
        $this->assertMatchesRegularExpression('/^t\|job_invoice\|'.$bare->id.'\|[0-9a-f]{6}$/', $data);
        $this->assertLessThanOrEqual(Telegram::CALLBACK_BYTES, strlen($data));

        // Pressing it only makes a draft, for you to check.
        Telegram::handleButton(['id' => 'q1', 'data' => $data, 'message' => ['message_id' => 9, 'date' => now()->getTimestamp(), 'chat' => ['id' => '42'],
            'text' => 'PO 5520 found for Arena get-out']], app(TodoActions::class));
        $made = Invoice::query()->where('work_job_id', $bare->id)->sole();
        $this->assertSame('draft', $made->status);
        $this->assertSame([], $this->telegramTo('sendDocument'), 'Nothing goes to anyone');
    }

    // 31
    public function test_once_per_po_even_when_the_same_po_comes_again_in_a_new_email(): void
    {
        $job = $this->job();
        $first = $this->poEmail($job);
        $this->assertSame(1, $this->sweep());
        $this->assertSame(0, $this->sweep(), 'Told already');

        // The same PO again, in another email (the first one taken off the job): still told once.
        Document::query()->where('id', $first->id)->orWhere('parent_id', $first->id)->update(['work_job_id' => null, 'job_linked_by' => null]);
        $this->poEmail($job, '4471', 'rules', '2027-03-05 09:00:00');
        $this->assertSame(0, $this->sweep());

        // Another PO for the job is news.
        Document::query()->whereNotNull('work_job_id')->update(['work_job_id' => null, 'job_linked_by' => null]);
        $this->poEmail($job, '4480', 'rules', '2027-03-06 09:00:00');
        $this->assertSame(1, $this->sweep());
        $this->assertSame(['PO 4471 found for Arena load-in', 'PO 4480 found for Arena load-in'], array_column($this->sent(), 'text'));
    }

    // 32
    public function test_nothing_in_the_quiet_hours_and_sent_after_eight(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-06-15 22:30:00', 'Europe/London'));
        $job = $this->job('booked', ['starts_on' => '2027-06-20', 'ends_on' => '2027-06-20']);
        $this->poEmail($job, '4471', 'rules', '2027-06-15 21:00:00');

        $this->assertSame(0, $this->sweep());
        $this->assertSame([], $this->sent());
        $this->assertSame([], Setting::get('po_found_told'), 'Nothing noted: it goes in the morning');

        $this->travelTo(CarbonImmutable::parse('2027-06-16 07:59:00', 'Europe/London'));
        $this->assertSame(0, $this->sweep());

        $this->travelTo(CarbonImmutable::parse('2027-06-16 08:11:00', 'Europe/London'));
        $this->assertSame(1, $this->sweep());
        $this->assertSame(['PO 4471 found for Arena load-in'], array_column($this->sent(), 'text'));
    }

    // 33
    public function test_linked_by_you_never_and_the_first_sweep_only_notes_what_is_there(): void
    {
        $yours = $this->job('booked', ['title' => 'Arena load-in']);
        $this->poEmail($yours, '4471', 'you');
        $this->assertSame(0, $this->sweep(), 'A PO you linked yourself sends nothing');

        // The first sweep after deploy: what's linked already is noted, nothing sent.
        Setting::put('po_found_seeded', false);
        $before = $this->job('booked', ['title' => 'Arena get-out']);
        $this->poEmail($before, '5520');
        $this->assertSame(0, $this->sweep());
        $this->assertTrue(Setting::get('po_found_seeded'));
        $this->assertArrayHasKey($before->id.':po:5520', Setting::get('po_found_told'));
        $this->assertSame(0, $this->sweep());

        // After that, a new one is told.
        $after = $this->job('booked', ['title' => 'Arena show day']);
        $this->poEmail($after, '6630');
        $this->assertSame(1, $this->sweep());
        $this->assertSame(['PO 6630 found for Arena show day'], array_column($this->sent(), 'text'));
    }

    // Fourth round (deploy check): a PO the old rules linked before deploy, its PDF not read yet, isn't news once it's
    // read: the first sweep notes every document the rules had linked, not only the ones read as POs.
    public function test_a_po_linked_before_deploy_and_read_later_is_not_told(): void
    {
        Setting::put('po_found_seeded', false);
        $job = $this->job('done', ['title' => 'Acme Conference', 'po_number' => 'PO 4471']);
        $email = $this->poEmail($job);
        $pdf = Document::query()->where('parent_id', $email->id)->sole();
        $pdf->update(['kind' => 'unknown', 'status' => 'new', 'extraction' => null]);
        $email->update(['kind' => 'email', 'status' => 'new']);
        // A file in a linked email that isn't linked itself is noted too.
        $other = $this->job('booked', ['title' => 'Arena show day']);
        $loose = $this->poEmail($other, '6630');
        $loosePdf = Document::query()->where('parent_id', $loose->id)->sole();
        $loosePdf->update(['kind' => 'unknown', 'status' => 'new', 'extraction' => null, 'work_job_id' => null, 'job_linked_by' => null]);

        $this->assertSame(0, $this->sweep());
        $this->assertTrue(Setting::get('po_found_seeded'));

        $pdf->update(['kind' => 'po', 'status' => 'extracted', 'extraction' => ['po' => ['po_number' => '4471', 'lines' => []]]]);
        $loosePdf->update(['kind' => 'po', 'status' => 'extracted', 'extraction' => ['po' => ['po_number' => '6630', 'lines' => []]]]);
        $this->travel(1)->hours();
        $this->assertSame(0, $this->sweep());
        $this->assertSame([], $this->sent());

        // One linked after deploy is told as before.
        $new = $this->job('booked', ['title' => 'Arena get-out']);
        $this->poEmail($new, '5520');
        $this->assertSame(1, $this->sweep());
        $this->assertSame(['PO 5520 found for Arena get-out'], array_column($this->sent(), 'text'));
    }

    // Fifth round: one email with POs for two jobs, linked to the first job while each PDF is linked to its own job,
    // all before deploy and read after: neither is news (the second job's PO is keyed by the email holding it).
    public function test_one_email_with_pos_for_two_jobs_linked_before_deploy_and_read_later_is_not_told(): void
    {
        Setting::put('po_found_seeded', false);
        $in = $this->job('booked', ['title' => 'Arena load-in']);
        $out = $this->job('booked', ['title' => 'Arena load-out']);
        $email = $this->poEmail($in);
        $email->update(['email_subject' => 'Purchase orders for the arena', 'text' => "Hi Alex,\n\nPOs attached for the load-in and the load-out.\n\nAcme Events"]);
        $first = Document::query()->where('parent_id', $email->id)->sole();
        $second = Document::query()->create(['parent_id' => $email->id, 'source' => 'gmail', 'original_name' => 'PO 4472.pdf', 'mime' => 'application/pdf',
            'sha256' => hash('sha256', 'p-out'), 'stored_path' => 'x/p-out', 'received_at' => '2027-03-01 09:00:00', 'text' => "PURCHASE ORDER\nPO number: 4472\nArena load-out technician",
            'kind' => 'unknown', 'status' => 'new', 'extraction' => null, 'work_job_id' => $out->id, 'job_linked_by' => 'rules']);
        $first->update(['kind' => 'unknown', 'status' => 'new', 'extraction' => null]);

        $this->assertSame(0, $this->sweep());
        $this->assertArrayHasKey($out->id.':'.$email->id, (array) Setting::get('po_found_told'));

        $first->update(['kind' => 'po', 'status' => 'extracted', 'extraction' => ['po' => ['po_number' => '4471', 'lines' => []]]]);
        $second->update(['kind' => 'po', 'status' => 'extracted', 'extraction' => ['po' => ['po_number' => '4472', 'lines' => []]]]);
        $this->travel(1)->hours();
        $this->assertSame(0, $this->sweep());
        $this->assertSame([], $this->sent());
    }

    public function test_with_its_buttons_refused_the_words_still_go_once(): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['api.telegram.org/*' => function (Request $r) {
            $this->telegram[] = ['method' => basename((string) parse_url($r->url(), PHP_URL_PATH))] + $r->data();

            return isset($r->data()['reply_markup'])
                ? Http::response(['ok' => false, 'description' => 'Bad Request: wrong HTTP URL'], 400)
                : Http::response(['ok' => true, 'result' => ['message_id' => count($this->telegram)]]);
        }]);
        $this->poEmail($this->job());

        $this->assertSame(1, $this->sweep());

        $sent = $this->sent();
        $this->assertCount(2, $sent);
        $this->assertSame('PO 4471 found for Arena load-in', $sent[1]['text']);
        $this->assertArrayNotHasKey('reply_markup', $sent[1]);
        $this->assertSame(0, $this->sweep(), 'Told once');
    }

    public function test_with_telegram_not_paired_nothing_is_sent_and_the_po_is_noted(): void
    {
        Setting::put('telegram_chat_id', null);
        $job = $this->job();
        $this->poEmail($job);

        $this->assertSame(0, $this->sweep());
        $this->assertSame([], $this->telegram);
        $this->assertArrayHasKey($job->id.':po:4471', Setting::get('po_found_told'));

        // Paired later: old news isn't sent.
        Setting::put('telegram_chat_id', '42');
        $this->assertSame(0, $this->sweep());
        $this->assertSame([], $this->sent());
    }

    public function test_cancelled_and_long_finished_jobs_and_at_most_three_a_sweep(): void
    {
        $this->poEmail($this->job('cancelled', ['title' => 'Called off']), '1111');
        $this->poEmail($this->job('done', ['title' => 'Last summer', 'starts_on' => '2026-08-01', 'ends_on' => '2026-08-01']), '2222', 'rules', '2026-07-20 09:00:00');
        foreach (['3301', '3302', '3303', '3304'] as $i => $po) {
            $this->poEmail($this->job('booked', ['title' => 'Arena day '.($i + 1)]), $po);
        }

        $this->assertSame(3, $this->sweep());
        $this->assertSame(1, $this->sweep(), 'The rest go next time');
        $this->assertSame(0, $this->sweep());
        $this->assertSame(['PO 3301 found for Arena day 1', 'PO 3302 found for Arena day 2', 'PO 3303 found for Arena day 3', 'PO 3304 found for Arena day 4'],
            array_column($this->sent(), 'text'));
    }

    /** @return list<array> */
    private function telegramTo(string $method): array
    {
        return array_values(array_filter($this->telegram, fn (array $t) => $t['method'] === $method));
    }

    // Third round: Telegram took "PO found" but its answer came after the call's timeout (a run near its end allows only
    // a few seconds). It's noted as told, so the next run doesn't tell it again, and the rest wait for that run. One
    // that never reached Telegram (no connection) is told next run.
    public function test_a_po_found_whose_answer_comes_late_is_not_told_twice(): void
    {
        $this->poEmail($this->job('booked', ['title' => 'Arena load-out']), '4471');
        $this->poEmail($this->job('booked', ['title' => 'Gala dinner']), '5502');
        $late = true;
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['api.telegram.org/*' => function (Request $r, array $options) use (&$late) {
            $this->telegram[] = ['method' => basename((string) parse_url($r->url(), PHP_URL_PATH)), 'timeout' => $options['timeout'] ?? null] + $r->data();
            if ($late) {
                throw new ConnectionException('cURL error 28: Operation timed out after 5001 milliseconds with 0 bytes received');
            }

            return Http::response(['ok' => true, 'result' => ['message_id' => count($this->telegram)]]);
        }]);

        // Near the end of a run: 7 seconds left, so the call waits 6 at most.
        Telegram::within(CarbonImmutable::now()->addSeconds(7)->addMilliseconds(500), fn () => $this->sweep());
        $this->assertSame(['PO 4471 found for Arena load-out'], array_column($this->sent(), 'text'), 'One try, and no words-only second go');
        $this->assertSame(6, $this->sent()[0]['timeout']);
        $this->assertArrayHasKey(WorkJob::query()->where('title', 'Arena load-out')->value('id').':po:4471', Setting::get('po_found_told'));

        $late = false;
        $this->travel(1)->hours();
        $this->sweep();
        $this->assertSame(['PO 4471 found for Arena load-out', 'PO 5502 found for Gala dinner'], array_column($this->sent(), 'text'), 'Told once; the one waiting goes next run');
    }

    public function test_a_po_found_that_never_reached_telegram_is_told_next_run(): void
    {
        $job = $this->job();
        $this->poEmail($job);
        $down = true;
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['api.telegram.org/*' => function (Request $r) use (&$down) {
            $this->telegram[] = ['method' => basename((string) parse_url($r->url(), PHP_URL_PATH))] + $r->data();
            if ($down) {
                throw new ConnectionException('cURL error 7: Failed to connect to api.telegram.org port 443 after 3 ms: Connection refused');
            }

            return Http::response(['ok' => true, 'result' => ['message_id' => count($this->telegram)]]);
        }]);

        $this->assertSame(0, $this->sweep());
        $this->assertSame([], (array) Setting::get('po_found_told'));
        $down = false;
        $this->travel(1)->hours();
        $this->assertSame(1, $this->sweep());
        $this->assertSame(['PO 4471 found for Arena load-in', 'PO 4471 found for Arena load-in'], array_column($this->sent(), 'text'), 'The first try never arrived');
        $this->assertFalse(PoFound::mayHaveArrived(new ConnectionException('cURL error 28: Connection timed out after 10001 milliseconds')));
        $this->assertFalse(PoFound::mayHaveArrived(new ConnectionException('cURL error 6: Could not resolve host: api.telegram.org')));
        $this->assertTrue(PoFound::mayHaveArrived(new ConnectionException('cURL error 28: Operation timed out after 5001 milliseconds with 0 bytes received')));
        $this->assertTrue(PoFound::mayHaveArrived(new ConnectionException('cURL error 28: Operation timed out after 20000 milliseconds with 0 out of 0 bytes received (see https://curl.haxx.se/libcurl/c/libcurl-errors.html) for https://api.telegram.org/bot0:x/sendMessage')));
        // Fourth round: libcurl's other connect-phase timeouts never left either (with a 10 s connect timeout under a 20 s
        // call, the TLS handshake or the resolver gives up first).
        foreach ([
            'cURL error 28: Connection timeout after 10001 ms (see https://curl.haxx.se/libcurl/c/libcurl-errors.html) for https://api.telegram.org/bot0:x/sendMessage',
            'cURL error 28: SSL connection timeout (see https://curl.haxx.se/libcurl/c/libcurl-errors.html) for https://api.telegram.org/bot0:x/sendMessage',
            "cURL error 28: Failed to resolve host 'api.telegram.org' with timeout after 10000 ms",
            'cURL error 28: Resolving timed out after 5000 milliseconds',
            'cURL error 7: Failed to connect to api.telegram.org port 443 after 3 ms: Connection refused',
        ] as $never) {
            $this->assertFalse(PoFound::mayHaveArrived(new ConnectionException($never)), $never);
        }
    }
}
