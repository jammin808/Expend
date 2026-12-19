<?php

namespace Tests\Feature\MailCalendar;

use App\Domain\Ai\AiClient;
use App\Domain\Ai\AiResult;
use App\Domain\Ai\AiUsage;
use App\Domain\Gmail\AutoReads;
use App\Domain\Gmail\GmailChangeCheck;
use App\Domain\Gmail\GmailScanner;
use App\Domain\Todo\TodoList;
use App\Jobs\HandleTelegramUpdate;
use App\Jobs\ReadDocument;
use App\Jobs\ReadTravelEmail;
use App\Models\Client;
use App\Models\Document;
use App\Models\DocumentArrival;
use App\Models\Setting;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Tests\Feature\Invoices\FakeGmail;
use Tests\Support\FakeAiClient;
use Tests\TestCase;

/**
 * Stage M, M2: work mail Expend keeps by itself is read with AI on its own, on the "reads" queue (so a Telegram press
 * on the default queue goes first), within the month's AI cap and at most 10 reads queued an hour. Mail older than 60
 * days, travel bookings and invitations wait for a press, as before. An invitation goes to the AI without its guests'
 * addresses.
 */
class AutoReadTest extends TestCase
{
    use RefreshDatabase;

    private FakeGmail $gmail;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Sleep::fake();
        $this->travelTo(CarbonImmutable::parse('2027-03-01 12:05:00', 'Europe/London'));
        $this->gmail = FakeGmail::install();
        Setting::put('anthropic_api_key', 'test-key');
        Setting::put('po_found_seeded', true);
        Client::query()->create(['name' => 'Acme Events', 'billing_email' => 'Acme Accounts <accounts@acme-events.example.test>']);
    }

    /** An email with enough to say to be worth the AI's read. */
    private function long(string $first = 'Hi Alex, here are the details for the arena load-in.'): string
    {
        return $first."\n\n".str_repeat('Crew call is at 8am at the loading bay, with lunch on site and parking on level 2. ', 5);
    }

    private function check(): void
    {
        app(GmailChangeCheck::class)->run('hourly');
    }

    private function email(string $subject): Document
    {
        return Document::query()->whereNull('parent_id')->where('email_subject', $subject)->sole();
    }

    /** Whether an automatic read of this document was queued on the reads queue. */
    private function readOnItsOwn(Document $document): bool
    {
        return Queue::pushed(ReadDocument::class, fn (ReadDocument $job, $queue) => $job->documentId === $document->id && $job->auto && $queue === 'reads')->isNotEmpty();
    }

    /** An AI that goes through the month's budget as the real one does: each call reserves $0.20, then costs it. */
    private function meteredAi(): AiClient
    {
        return new class implements AiClient
        {
            public function send(array $params): AiResult
            {
                $reservation = AiUsage::guard(0.20);
                AiUsage::record('test-model', 0, 10_000, 0, $reservation);

                return FakeAiClient::json(['entries' => []]);
            }
        };
    }

    // 17
    public function test_work_mail_the_check_keeps_is_read_on_the_reads_queue_and_an_invitation_is_not(): void
    {
        Queue::fake();
        $this->gmail->arrive('Acme Producer <producer@acme-events.example.test>', 'Crew for the arena', ['text' => $this->long(), 'files' => ['crew-sheet.pdf' => '%PDF-1.4 crew sheet']]);
        $this->gmail->arrive('Venue Team <team@venue.example.test>', 'Invitation: Arena load-in', ['text' => $this->long(),
            'files' => ['invite.ics' => "BEGIN:VCALENDAR\r\nBEGIN:VEVENT\r\nSUMMARY:Arena load-in\r\nDTSTART:20270310T080000Z\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n"]]);

        $this->check();

        $email = $this->email('Crew for the arena');
        $pdf = Document::query()->where('parent_id', $email->id)->where('original_name', 'crew-sheet.pdf')->sole();
        $this->assertTrue($this->readOnItsOwn($email), 'The email');
        $this->assertTrue($this->readOnItsOwn($pdf), 'Its PDF');
        $this->assertSame(['queued', 'queued'], [$email->fresh()->status, $pdf->fresh()->status]);
        $this->assertSame(['client', true], [DocumentArrival::query()->where('document_id', $email->id)->value('reason'), DocumentArrival::query()->where('document_id', $email->id)->sole()->auto_read]);

        $invite = $this->email('Invitation: Arena load-in');
        $arrival = DocumentArrival::query()->where('document_id', $invite->id)->sole();
        $this->assertSame(['invite', false], [$arrival->reason, $arrival->auto_read]);
        $this->assertSame([], Queue::pushed(ReadDocument::class, fn (ReadDocument $job) => in_array($job->documentId, Document::query()->where('id', $invite->id)->orWhere('parent_id', $invite->id)->pluck('id')->all(), true))->all(),
            'An invitation waits for a press (Stage C reads the file exactly)');
        Queue::assertPushed(ReadDocument::class, 2);
        $this->assertSame(2, AutoReads::used());
    }

    // 17
    public function test_with_reading_off_nothing_is_read_on_its_own(): void
    {
        Queue::fake();
        Setting::put('ai_extraction', 'off');
        $this->gmail->arrive('Acme Producer <producer@acme-events.example.test>', 'Crew for the arena', ['text' => $this->long(), 'files' => ['crew-sheet.pdf' => '%PDF-1.4 crew sheet']]);

        $this->check();

        $this->assertSame('new', $this->email('Crew for the arena')->status, 'Kept, not read');
        Queue::assertNotPushed(ReadDocument::class);
        $this->assertSame(0, AutoReads::drain());
    }

    // 17
    public function test_old_mail_and_travel_bookings_are_read_as_before(): void
    {
        Queue::fake();
        $old = $this->gmail->arrive('Acme Producer <producer@acme-events.example.test>', 'Last autumn', ['text' => $this->long(), 'at' => now()->subDays(61)->timestamp]);
        $hotel = $this->gmail->arrive('Premier Inn <bookings@premierinn.example.test>', 'Your booking', ['text' => $this->long('Your stay in Leeds is booked.'), 'files' => ['booking.pdf' => '%PDF-1.4 booking']]);
        $scanner = app(GmailScanner::class);

        $scanner->store($old['id'], 'check', 'client');
        $scanner->store($hotel['id'], 'hotels');

        $this->assertFalse(DocumentArrival::query()->where('document_id', $this->email('Last autumn')->id)->sole()->auto_read, 'Over 60 days: waits for a press');
        $this->assertSame('new', $this->email('Last autumn')->status);
        $this->assertFalse(DocumentArrival::query()->where('document_id', $this->email('Your booking')->id)->sole()->auto_read);
        Queue::assertPushed(ReadTravelEmail::class, 1);
        Queue::assertNotPushed(ReadDocument::class);
        $this->assertSame(0, AutoReads::drain(), 'Neither waits to be read on its own');
    }

    // 18
    public function test_a_read_refused_at_the_cap_waits_and_is_queued_again_once_there_is_room(): void
    {
        Setting::put('intel_cycle', 'off');
        Setting::put('ai_monthly_cap_usd', 10);
        AiUsage::record('test-model', 0, (int) round(9.95 * 50_000)); // the assistant's: $0.05 left
        $this->app->instance(AiClient::class, $this->meteredAi());
        $m = $this->gmail->arrive('Acme Producer <producer@acme-events.example.test>', 'Crew for the arena', ['text' => $this->long()]);

        app(GmailScanner::class)->store($m['id'], 'check', 'client'); // the sync queue reads it at once

        $email = $this->email('Crew for the arena');
        $this->assertSame(ReadDocument::WAITING, $email->status, 'Waits, though the cycle is off: the hourly check reads it again');
        $this->assertStringContainsString('spending cap', (string) $email->error);
        $health = collect(TodoList::build(100)['items'])->keyBy('key');
        $this->assertSame('1 document not read: the AI spending cap was reached', $health['health:ai_cap']['title'] ?? null);

        Queue::fake();
        $this->assertSame(0, AutoReads::drain(), 'Not a read’s worth left');
        Setting::put('ai_monthly_cap_usd', 20);
        $this->assertSame(1, AutoReads::drain());
        $this->assertTrue($this->readOnItsOwn($email));
        $this->assertSame('queued', $email->fresh()->status);
        $this->assertSame(0, AutoReads::drain(), 'Queued once');
    }

    // 18a
    public function test_at_most_ten_reads_are_queued_an_hour_and_the_rest_wait_for_the_next_check(): void
    {
        Queue::fake();
        for ($i = 1; $i <= 14; $i++) {
            $this->gmail->arrive('Acme Producer <producer@acme-events.example.test>', "Crew call {$i}", ['text' => $this->long("Hi Alex, crew call {$i} for the arena."), 'at' => now()->subMinutes(60 - $i)->timestamp]);
        }

        $this->check();

        Queue::assertPushed(ReadDocument::class, 10);
        $waiting = Document::query()->whereNull('parent_id')->where('status', 'new')->orderBy('email_subject')->pluck('email_subject')->all();
        $this->assertSame(['Crew call 1', 'Crew call 2', 'Crew call 3', 'Crew call 4'], $waiting, 'Gmail lists the newest first: the four oldest wait');
        $this->assertSame(14, DocumentArrival::query()->where('auto_read', true)->count());
        $this->assertSame(['count' => 4], array_intersect_key(AutoReads::waiting(), ['count' => 0]));
        $gmail = $this->actingAs(User::factory()->create())->get('/settings/integrations')->assertOk()->viewData('page')['props']['gmail'];
        $this->assertSame([4, 10], [$gmail['check']['reading'], $gmail['check']['per_hour']]);

        // The next hour's check queues them.
        $this->travel(1)->hours();
        $this->check();

        Queue::assertPushed(ReadDocument::class, 14);
        $this->assertSame(0, Document::query()->whereNull('parent_id')->where('status', 'new')->count());
        $this->assertSame(0, AutoReads::waiting()['count']);
    }

    // 18a (last part): mail still waiting for the allowance a day later is a Gmail health item.
    public function test_kept_mail_waiting_over_a_day_for_the_allowance_is_a_gmail_health_item(): void
    {
        Queue::fake();
        Setting::put('google_client_id', 'abc.apps.googleusercontent.com');
        Setting::put('google_client_secret', 'secret');
        for ($i = 1; $i <= 14; $i++) {
            $this->gmail->arrive('Acme Producer <producer@acme-events.example.test>', "Crew call {$i}", ['text' => $this->long("Hi Alex, crew call {$i} for the arena."), 'at' => now()->subMinutes(60 - $i)->timestamp]);
        }
        $this->check();
        $this->assertSame(4, AutoReads::waiting()['count']);
        $this->assertArrayNotHasKey('health:gmail', collect(TodoList::build()['items'])->keyBy('key')->all(), 'Waiting an hour is normal');

        // 25 hours later, the checks still run but each hour's allowance has gone on newer mail.
        $this->travel(25)->hours();
        for ($i = 0; $i < AutoReads::PER_HOUR; $i++) {
            AutoReads::take();
        }
        $this->check();

        $this->assertSame(4, AutoReads::waiting()['count']);
        $item = collect(TodoList::build()['items'])->keyBy('key')->all()['health:gmail'];
        $this->assertSame(['health', '4 work emails not read yet'], [$item['group'], $item['title']]);
        $this->assertSame('Expend reads up to 10 work emails an hour with AI, so it doesn’t spend your monthly limit on a burst of mail. The oldest has waited since 1 Mar. They’re read by themselves; open one to read it now.', $item['detail']);
    }

    // 18b
    public function test_a_po_search_reads_its_first_two_passes_and_a_broad_hit_only_when_it_looks_like_a_po(): void
    {
        Queue::fake();
        $number = $this->gmail->arrive('Acme Accounts <accounts@acme-events.example.test>', 'Your booking 4471', ['text' => $this->long('Hi Alex, booking 4471 is confirmed.')]);
        $words = $this->gmail->arrive('Acme Accounts <accounts@acme-events.example.test>', 'Order number for March', ['text' => $this->long()]);
        $broad = $this->gmail->arrive('Venue Team <team@venue.example.test>', 'Parking at the arena', ['text' => $this->long('Parking is on level 2.')]);
        $broadPo = $this->gmail->arrive('Venue Team <team@venue.example.test>', 'PO for the arena', ['text' => $this->long('The PO is with the producer.')]);
        $scanner = app(GmailScanner::class);

        $scanner->store($number['id'], 'po_search', 'po_number');
        $scanner->store($words['id'], 'po_search', 'client_po');
        $scanner->store($broad['id'], 'po_search', 'broad');
        $scanner->store($broadPo['id'], 'po_search', 'broad');

        $this->assertTrue($this->readOnItsOwn($this->email('Your booking 4471')), 'Pass 1');
        $this->assertTrue($this->readOnItsOwn($this->email('Order number for March')), 'Pass 2');
        $this->assertTrue($this->readOnItsOwn($this->email('PO for the arena')), 'Broad, with PO in the subject');
        $parking = $this->email('Parking at the arena');
        $this->assertFalse($this->readOnItsOwn($parking));
        $this->assertSame('new', $parking->status, 'Kept, not read');
        $arrival = DocumentArrival::query()->where('document_id', $parking->id)->sole();
        $this->assertSame(['broad', false], [$arrival->reason, $arrival->auto_read]);
        $this->assertSame('Found by the job’s Gmail search', DocumentArrival::words($arrival->reason), 'Listed in the read log');
        Queue::assertPushed(ReadDocument::class, 3);
    }

    // 18c
    public function test_a_telegram_press_waiting_on_the_default_queue_goes_before_an_automatic_read(): void
    {
        config(['queue.default' => 'database']);
        $doc = Document::query()->create(['source' => 'gmail', 'original_name' => 'crew.eml', 'mime' => 'message/rfc822', 'size' => 10, 'sha256' => str_repeat('a', 64),
            'stored_path' => 'documents/crew.eml', 'kind' => 'email', 'status' => 'queued']);
        ReadDocument::dispatch($doc->id, null, true)->onQueue('reads');
        HandleTelegramUpdate::dispatch(['update_id' => 1]);
        $this->assertSame(['default', 'reads'], DB::table('jobs')->orderBy('queue')->pluck('queue')->all());

        Artisan::call('queue:work', ['connection' => 'database', '--queue' => 'default,reads', '--once' => true]);

        $this->assertSame(['reads'], DB::table('jobs')->pluck('queue')->all(), 'The Telegram update was handled first');
        $this->assertSame('queued', $doc->fresh()->status);
    }

    // 18e
    public function test_an_invitation_goes_to_the_ai_without_its_guests_addresses(): void
    {
        $ai = new FakeAiClient;
        $this->app->instance(AiClient::class, $ai);
        $ics = "BEGIN:VCALENDAR\r\nMETHOD:REQUEST\r\nBEGIN:VEVENT\r\nSUMMARY:Arena load-in\r\nORGANIZER;CN=Acme Producer:mailto:producer@acme-events.example.test\r\n"
            ."ATTENDEE;CN=Sam Jones:mailto:sam.jones@crew.example.test\r\nDTSTART:20270310T080000Z\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
        $m = $this->gmail->arrive('Acme Producer <producer@acme-events.example.test>', 'Invitation: Arena load-in', [
            'text' => $this->long("You have been invited to Arena load-in.\nGuests: Sam Jones <sam.jones@crew.example.test>, mailto:jo.brown@crew.example.test"),
            'headers' => ['Cc' => 'Sam Jones <sam.jones@crew.example.test>'],
            'calendar' => $ics, 'files' => ['invite.ics' => $ics."X-COPY:1\r\n"],
        ]);

        app(GmailScanner::class)->store($m['id'], 'thread', 'same_conversation'); // read on its own, at once (sync queue)

        $email = $this->email('Invitation: Arena load-in');
        $sent = collect($ai->requests)->map(fn (array $r) => json_encode($r['messages'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        // Stage C (C3): the calendar file itself is never sent to the AI (Calendar\InviteReader reads it exactly).
        $this->assertCount(1, $sent, 'The email only, not its calendar file');
        $this->assertStringNotContainsString('BEGIN:VCALENDAR', $sent[0]);
        $mail = $sent->first(fn (string $s) => str_contains($s, 'You have been invited'));
        $this->assertNotNull($mail);
        $this->assertStringContainsString('producer@acme-events.example.test', $mail, 'The sender stays');
        foreach ($sent as $request) {
            $this->assertStringNotContainsString('sam.jones@crew.example.test', $request);
            $this->assertStringNotContainsString('jo.brown@crew.example.test', $request);
        }
        preg_match('#<document name=[^>]*>(.*?)</document>#s', json_decode($mail, true)[0]['content'][0]['text'] ?? '', $block);
        preg_match_all('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $block[1] ?? '', $addresses);
        $this->assertSame(['producer@acme-events.example.test'], array_values(array_unique(array_map('strtolower', $addresses[0]))), 'No other address goes');
        $this->assertStringContainsString('sam.jones@crew.example.test', (string) $email->fresh()->text, 'The stored text is unchanged');

        // An ordinary client email goes as it is: its contact address is checked against its text.
        $ai->requests = [];
        $plain = $this->gmail->arrive('Acme Producer <producer@acme-events.example.test>', 'Crew for the arena', ['text' => $this->long('Hi Alex, call Sam Jones on sam.jones@crew.example.test about the crew.')]);
        app(GmailScanner::class)->store($plain['id'], 'check', 'client');
        $this->assertStringContainsString('sam.jones@crew.example.test', json_encode($ai->requests[0]['messages'] ?? [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
}
