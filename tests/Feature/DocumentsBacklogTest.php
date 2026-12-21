<?php

namespace Tests\Feature;

use App\Console\Commands\DocumentsBacklog;
use App\Domain\Ai\AiClient;
use App\Domain\Ai\AiUsage;
use App\Domain\Documents\DocumentIntake;
use App\Domain\Documents\NotRead;
use App\Domain\Gmail\GmailScanner;
use App\Domain\Intel\Cycle\Steps\AcquireRetryReads;
use App\Domain\Quick\QuickEntries;
use App\Domain\Travel\TravelReader;
use App\Domain\Verification\Verifier;
use App\Jobs\ReadDocument;
use App\Jobs\ReadTravelEmail;
use App\Models\AuditEvent;
use App\Models\Document;
use App\Models\GmailMessage;
use App\Models\Setting;
use App\Models\TravelItem;
use App\Models\User;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeAiClient;
use Tests\TestCase;

/**
 * Dec 2026: of 3,399 documents "Not read yet", 2,463 were booking emails the travel reader had read (it never said so on
 * the document) and calendar files read exactly; Trainline (thetrainline.com) and Veezu mail had been kept by the work
 * searches and never read as journeys; and about 900 work emails and files from before Expend read work mail on its own
 * had never been read. Labels for what needs no AI read, travel mail to the travel reader, and a daily backlog read.
 */
class DocumentsBacklogTest extends TestCase
{
    use RefreshDatabase;

    private FakeAiClient $ai;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ai = new FakeAiClient;
        $this->app->instance(AiClient::class, $this->ai);
        Setting::put('anthropic_api_key', 'sk-ant-test');
        Setting::put('ai_extraction', 'on_demand');
        Setting::put('ai_monthly_cap_usd', 50);
        Queue::fake();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function email(string $from, string $subject, string $body, string $sentAt = '2026-03-02 09:00:00', bool $html = false): Document
    {
        $raw = "From: {$from}\r\nTo: alex@example.test\r\nSubject: {$subject}\r\nDate: ".date('r', strtotime($sentAt))."\r\nMIME-Version: 1.0\r\n"
            .'Content-Type: '.($html ? 'text/html' : 'text/plain')."; charset=utf-8\r\n\r\n{$body}\r\n";

        return app(DocumentIntake::class)->store($raw, $subject.'.eml', 'message/rfc822', 'gmail', ['from' => $from, 'subject' => $subject, 'received_at' => $sentAt]);
    }

    private function kept(Document $email, string $search, string $status = 'stored'): GmailMessage
    {
        return GmailMessage::query()->create(['message_id' => 'm-'.$email->id, 'search' => $search, 'email_from' => $email->email_from,
            'subject' => $email->email_subject, 'sent_at' => $email->received_at, 'document_id' => $email->id, 'status' => $status]);
    }

    private function file(Document $email, string $name, string $mime, string $contents): Document
    {
        return app(DocumentIntake::class)->store($contents, $name, $mime, 'gmail', ['received_at' => $email->received_at?->format('Y-m-d H:i:s')], $email->id);
    }

    private function trainlineEmail(): Document
    {
        $data = json_encode(['@context' => 'http://schema.org', '@type' => 'TrainReservation', 'reservationNumber' => 'TL-55120',
            'reservationFor' => ['@type' => 'TrainTrip', 'departureTime' => '2026-03-12T07:10:00+00:00',
                'departureStation' => ['@type' => 'TrainStation', 'name' => 'Wolverhampton'], 'arrivalStation' => ['@type' => 'TrainStation', 'name' => 'Birmingham International']],
            'totalPrice' => '9.80', 'priceCurrency' => 'GBP']);

        return $this->email('Trainline <auto-confirm@info.thetrainline.com>', 'Your booking confirmation for Wolverhampton to Birmingham International',
            "<html><head><script type=\"application/ld+json\">{$data}</script></head><body><p>Your journey on 12 March 2026. Booking reference TL-55120.</p></body></html>", '2026-03-02 09:00:00', true);
    }

    private function invite(): string
    {
        return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Example//EN\r\nBEGIN:VEVENT\r\nUID:trip-1@example.test\r\nDTSTAMP:20260302T090000Z\r\n"
            ."DTSTART:20260312T071000Z\r\nDTEND:20260312T073000Z\r\nSUMMARY:Wolverhampton to Birmingham International\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
    }

    private function longWork(string $subject): string
    {
        return "Hi Alex,\n\nPlease find the booking details for {$subject} below. Load in from 07:00 at the main hall, crew call 07:30, "
            .'show runs 09:00 to 17:30 and the de-rig follows straight after. Parking is in the crew car park; bring your own PPE. '
            .'Rate as agreed, invoice on completion quoting the PO number. Thanks, Sam at Acme Events'."\n";
    }

    public function test_the_travel_reader_labels_the_email_and_its_unread_files_but_not_a_read_one(): void
    {
        $email = $this->trainlineEmail();
        $receipt = $this->file($email, 'receipt.txt', 'text/plain', 'Receipt TL-55120 £9.80');
        $read = $this->file($email, 'ticket.txt', 'text/plain', 'Ticket');
        $read->update(['status' => 'extracted']);
        $message = $this->kept($email, 'travel');

        (new ReadTravelEmail($message->id))->handle(app(TravelReader::class), app(Verifier::class));

        $this->assertSame('read', $message->fresh()->status);
        $this->assertCount(0, $this->ai->requests, 'Structured data: no AI');
        $this->assertSame(1, TravelItem::query()->where('reference', 'TL-55120')->count());
        $this->assertSame([NotRead::STATUS, NotRead::TRAVEL], [$email->fresh()->status, $email->fresh()->error]);
        $this->assertSame([NotRead::STATUS, NotRead::TRAVEL_FILE], [$receipt->fresh()->status, $receipt->fresh()->error]);
        $this->assertSame('extracted', $read->fresh()->status, 'A read file keeps its read');
    }

    public function test_an_email_that_still_needs_ai_with_ai_off_is_not_labelled(): void
    {
        Setting::put('ai_extraction', 'off');
        $email = $this->email('Veezu <receipts@veezu.co.uk>', 'Your Veezu receipt', "Thanks for travelling with us.\nYour trip on 12 March 2026\nTotal £14.20");
        $message = $this->kept($email, 'travel');

        app()->call([new ReadTravelEmail($message->id), 'handle']);

        $this->assertSame('needs_ai', $message->fresh()->status);
        $this->assertSame('new', $email->fresh()->status);
    }

    public function test_a_calendar_file_is_labelled_as_read_exactly(): void
    {
        $email = $this->email('Trainline <auto-confirm@info.thetrainline.com>', 'Your tickets', 'Your e-tickets are attached.');
        $ics = $this->file($email, 'trip.ics', 'text/calendar', $this->invite());

        $this->assertSame([NotRead::STATUS, NotRead::INVITE], [$ics->fresh()->status, $ics->fresh()->error]);
        $this->assertNotContains($ics->id, DocumentsBacklog::work(Carbon::now()->addDay()->toImmutable())->pluck('id'));
    }

    public function test_thetrainline_and_veezu_are_travel_companies(): void
    {
        $this->assertSame('travel', GmailScanner::travelSearchFor('Trainline <auto-confirm@info.thetrainline.com>'));
        $this->assertSame('travel', GmailScanner::travelSearchFor('Veezu <receipts@veezu.co.uk>'));
        $this->assertSame('Trainline', TravelReader::providerFrom('Trainline <auto-confirm@info.thetrainline.com>'));
        $this->assertSame('Veezu', TravelReader::providerFrom('Veezu <receipts@veezu.co.uk>'));
        $this->assertNull(GmailScanner::travelSearchFor('Sam <sam@acme-events.example.test>'));
    }

    public function test_tidy_sends_travel_mail_to_the_travel_reader_and_labels_what_needs_no_read(): void
    {
        $train = $this->kept($this->trainlineEmail(), 'job_documents');
        $taxi = $this->kept($this->email('Veezu <receipts@veezu.co.uk>', 'Booking confirmation', "Thanks for travelling with us.\nYour trip on 12 March 2026\nTotal £14.20"), 'job_documents');
        $stay = $this->email('Hotel <stay@hotel.example.test>', 'Your stay', 'Thanks for staying.');
        $stayFile = $this->file($stay, 'folio.txt', 'text/plain', 'Folio');
        $this->kept($stay, 'hotels', 'no_booking');
        $news = $this->email('Shop <news@mail.shop.example.test>', 'Invite to our festive tasting', $this->longWork('the tasting'));
        $newsFile = $this->file($news, 'menu.txt', 'text/plain', 'Menu');
        $this->kept($news, 'job_documents');
        $work = $this->email('Sam <sam@acme-events.example.test>', 'Booking Confirmation - Acme Awards', $this->longWork('Acme Awards'));
        $this->kept($work, 'job_documents');

        $this->artisan('ledger:documents-backlog', ['--tidy' => true, '--dry-run' => true])->assertSuccessful();
        $this->assertSame('job_documents', $train->fresh()->search, 'A dry run changes nothing');
        $this->assertSame('new', $stay->fresh()->status);
        Queue::assertNothingPushed();

        $this->artisan('ledger:documents-backlog', ['--tidy' => true, '--skip-from' => 'shop.example.test', '--start' => '2027-01-01'])->assertSuccessful();

        $this->assertSame('travel', $train->fresh()->search);
        $this->assertSame('travel', $taxi->fresh()->search);
        Queue::assertPushedOn(QuickEntries::READ_QUEUE, ReadTravelEmail::class, fn ($job) => $job->gmailMessageId === $train->id);
        Queue::assertNotPushed(ReadTravelEmail::class, fn ($job) => $job->gmailMessageId === $taxi->id); // needs AI: left for the daily reads
        $this->assertSame([NotRead::STATUS, NotRead::TRAVEL], [$stay->fresh()->status, $stay->fresh()->error]);
        $this->assertSame('new', $stayFile->fresh()->status, 'No booking found there: its files keep waiting for a read');
        $this->assertSame([NotRead::STATUS, NotRead::NOT_WORK], [$news->fresh()->status, $news->fresh()->error]);
        $this->assertSame(NotRead::STATUS, $newsFile->fresh()->status);
        $this->assertSame('new', $work->fresh()->status, 'Work mail waits for its read');
        $this->assertSame('2027-01-01', Setting::get(DocumentsBacklog::SETTING));
        $event = AuditEvent::query()->where('action', 'documents.tidied')->sole();
        $this->assertSame('you', $event->actor);
        $this->assertSame(2, $event->after['to_travel']);
        $this->assertSame(1, $event->after['read_free']);
    }

    public function test_the_daily_reads_wait_for_the_start_date_then_read_newest_work_first_within_the_budget(): void
    {
        Carbon::setTestNow('2026-12-21 12:00:00');
        $old = $this->email('Sam <sam@acme-events.example.test>', 'Booking Confirmation - Spring Show', $this->longWork('the Spring Show'), '2025-05-01 09:00:00');
        $this->kept($old, 'job_documents');
        $new = $this->email('Sam <sam@acme-events.example.test>', 'Purchase Order PO-7781', $this->longWork('the Autumn Expo'), '2026-10-01 09:00:00');
        $po = $this->file($new, 'PO-7781.txt', 'text/plain', 'Purchase Order PO-7781 Acme Events £450.00');
        $logo = $this->file($new, 'logo.png', 'image/png', str_repeat('x', 2_000));
        $ics = $this->file($new, 'invite.ics', 'text/calendar', $this->invite());
        $this->kept($new, 'job_documents');
        $short = $this->email('Sam <sam@acme-events.example.test>', 'Re: PO', 'Thanks!', '2026-10-02 09:00:00');
        $this->kept($short, 'job_documents');
        $taxi = $this->kept($this->email('Veezu <receipts@veezu.co.uk>', 'Your receipt', "Thanks for travelling with us.\nYour trip on 12 March 2026\nTotal £14.20"), 'travel');
        Setting::put(DocumentsBacklog::SETTING, '2027-01-01');

        $this->artisan('ledger:documents-backlog')->expectsOutputToContain('read from 1 Jan 2027')->assertSuccessful();
        Queue::assertNothingPushed();

        // Mail kept after the start date isn't the backlog: it's read the usual way.
        Carbon::setTestNow('2027-01-02 05:23:00');
        $later = $this->email('Sam <sam@acme-events.example.test>', 'Booking Confirmation - New Year', $this->longWork('New Year'), '2027-01-02 05:00:00');
        $this->kept($later, 'job_documents');

        $this->artisan('ledger:documents-backlog')->assertSuccessful();

        $queued = [];
        Queue::assertPushedOn(QuickEntries::READ_QUEUE, ReadDocument::class, function ($job) use (&$queued) {
            $queued[] = $job->documentId;

            return $job->auto;
        });
        $this->assertCount(3, $queued);
        $this->assertEqualsCanonicalizing([$new->id, $po->id], array_slice($queued, 0, 2));
        $this->assertSame($old->id, $queued[2], 'Newest first: the October email and its PO, then May 2025');
        foreach ([$logo, $ics, $short, $later] as $skipped) {
            $this->assertNotContains($skipped->id, $queued);
        }
        $this->assertSame('queued', $po->fresh()->status);
        Queue::assertPushedOn(QuickEntries::READ_QUEUE, ReadTravelEmail::class, fn ($job) => $job->gmailMessageId === $taxi->id);
        $this->assertSame(1, AuditEvent::query()->where('action', 'documents.backlog_read')->count());
    }

    public function test_the_daily_reads_keep_the_reserve_and_stop_for_good_once_done(): void
    {
        Carbon::setTestNow('2026-12-21 12:00:00');
        $email = $this->email('Sam <sam@acme-events.example.test>', 'Booking Confirmation - Spring Show', $this->longWork('the Spring Show'), '2025-05-01 09:00:00');
        $this->kept($email, 'job_documents');
        Setting::put(DocumentsBacklog::SETTING, '2027-01-01');
        Carbon::setTestNow('2027-01-02 05:23:00');

        Setting::put('ai_monthly_cap_usd', DocumentsBacklog::RESERVE_USD + 0.1);
        $this->artisan('ledger:documents-backlog')->expectsOutputToContain('down to its reserve')->assertSuccessful();
        Queue::assertNothingPushed();

        Setting::put('ai_monthly_cap_usd', 50);
        $email->update(['status' => 'extracted']);
        $this->artisan('ledger:documents-backlog')->expectsOutputToContain('nothing left')->assertSuccessful();
        $this->assertNull(DocumentsBacklog::startsOn());
        $this->assertSame(1, AuditEvent::query()->where('action', 'documents.backlog_done')->count());
    }

    public function test_a_labelled_document_can_still_be_read_and_the_list_filters_it(): void
    {
        $email = $this->email('Shop <news@mail.shop.example.test>', 'Offers', 'Offers');
        $file = $this->file($email, 'flyer.txt', 'text/plain', 'Flyer');
        NotRead::mark($file, NotRead::NOT_WORK);

        $this->assertFalse(NotRead::mark($file->fresh(), NotRead::TRAVEL), 'Labelled once');
        $file->update(['status' => 'extracted']);
        $this->assertFalse(NotRead::mark($file->fresh(), NotRead::NOT_WORK), 'A read is never labelled over');

        $this->actingAs(User::factory()->create());
        NotRead::mark($email, NotRead::NOT_WORK);
        $this->get('/documents?status=skipped')->assertOk()->assertInertia(fn ($page) => $page->where('documents.0.id', $email->id)->where('documents.0.status', 'skipped'));
    }

    public function test_a_booking_email_with_no_booking_keeps_its_pdf_for_a_read(): void
    {
        Carbon::setTestNow('2026-12-21 12:00:00');
        $email = $this->email('Events <events@hotel.example.test>', 'Your purchase order', 'Please see the attached order for the conference.');
        $pdf = $this->file($email, 'PO-2201.pdf', 'application/pdf', '%PDF-1.4 PO-2201');
        $pdf->update(['status' => 'new']);
        $message = $this->kept($email, 'hotels');

        app()->call([new ReadTravelEmail($message->id), 'handle']);

        $this->assertSame('no_booking', $message->fresh()->status);
        $this->assertSame(NotRead::STATUS, $email->fresh()->status, 'The email itself was read');
        $this->assertSame('new', $pdf->fresh()->status, 'Its PDF was not: it may be a PO');
        $this->assertContains($pdf->id, DocumentsBacklog::work(Carbon::now()->addDay()->toImmutable())->pluck('id'));
    }

    public function test_tidy_leaves_travel_mail_already_read_as_work_mail(): void
    {
        $email = $this->trainlineEmail();
        $email->update(['status' => 'extracted']);
        $message = $this->kept($email, 'job_documents');

        $this->artisan('ledger:documents-backlog', ['--tidy' => true])->assertSuccessful();

        $this->assertSame('job_documents', $message->fresh()->search);
        Queue::assertNothingPushed();
    }

    public function test_no_backlog_reads_while_reading_is_off_and_nothing_is_called_done(): void
    {
        Carbon::setTestNow('2026-12-21 12:00:00');
        $email = $this->email('Sam <sam@acme-events.example.test>', 'Booking Confirmation - Spring Show', $this->longWork('the Spring Show'), '2025-05-01 09:00:00');
        $this->kept($email, 'job_documents');
        Setting::put(DocumentsBacklog::SETTING, '2027-01-01');
        Carbon::setTestNow('2027-01-02 05:23:00');
        Setting::put('ai_extraction', 'off');

        $this->artisan('ledger:documents-backlog')->expectsOutputToContain('Reading documents is off')->assertSuccessful();

        Queue::assertNothingPushed();
        $this->assertSame('new', $email->fresh()->status);
        $this->assertSame('2027-01-01', Setting::get(DocumentsBacklog::SETTING));
        $this->assertSame(0, AuditEvent::query()->where('action', 'documents.backlog_done')->count());
    }

    public function test_the_daily_reads_stop_at_the_day_s_limit_and_at_the_budget(): void
    {
        Carbon::setTestNow('2026-12-21 12:00:00');
        foreach (range(1, DocumentsBacklog::PER_DAY + 2) as $i) {
            $this->kept($this->email('Sam <sam@acme-events.example.test>', "Booking Confirmation - Show {$i}", $this->longWork("Show {$i}"), sprintf('2026-05-%02d 09:00:00', $i)), 'job_documents');
        }
        $waiting = $this->email('Sam <sam@acme-events.example.test>', 'Booking Confirmation - Waiting', $this->longWork('Waiting'), '2026-06-01 09:00:00');
        $waiting->update(['status' => ReadDocument::WAITING]);
        $this->kept($waiting, 'job_documents');
        $taxi = $this->kept($this->email('Veezu <receipts@veezu.co.uk>', 'Your receipt', "Thanks for travelling with us.\nYour trip on 12 March 2026\nTotal £14.20"), 'travel');
        Setting::put(DocumentsBacklog::SETTING, '2027-01-01');
        Carbon::setTestNow('2027-01-02 05:23:00');

        $this->artisan('ledger:documents-backlog')->assertSuccessful();

        Queue::assertPushed(ReadDocument::class, DocumentsBacklog::PER_DAY);
        Queue::assertNotPushed(ReadDocument::class, fn ($job) => ! $job->auto);
        Queue::assertPushed(ReadDocument::class, fn ($job) => $job->documentId === $waiting->id);
        Queue::assertNotPushed(ReadTravelEmail::class, fn ($job) => $job->gmailMessageId === $taxi->id); // the day's reads are used

        // Room for only part of a day: as many as fit above the reserve.
        Queue::fake();
        Document::query()->where('status', 'queued')->update(['status' => 'extracted']);
        $fit = 2;
        Setting::put('ai_monthly_cap_usd', 50);
        $spare = AiUsage::available('reading') - DocumentsBacklog::RESERVE_USD;
        Setting::put('ai_monthly_cap_usd', 50 - $spare + ($fit + 0.5) * AcquireRetryReads::READ_USD);
        $this->artisan('ledger:documents-backlog')->assertSuccessful();
        Queue::assertPushed(ReadDocument::class, $fit);
    }

    public function test_senders_you_say_are_not_work_are_never_read_and_can_be_taken_back(): void
    {
        Carbon::setTestNow('2026-12-21 12:00:00');
        $offer = $this->email('Hotels <deals@offers.example.test>', 'Your exclusive offer', "Thanks for travelling with us.\nYour trip on 12 March 2026\nTotal £14.20");
        $message = $this->kept($offer, 'hotels');

        $this->artisan('ledger:documents-backlog', ['--tidy' => true, '--skip-from' => 'offers.example.test'])->assertSuccessful();
        $this->assertSame(NotRead::NOT_WORK, $offer->fresh()->error);
        $this->assertNotContains($message->id, DocumentsBacklog::travel(Carbon::now()->addDay()->toImmutable())->pluck('id'));

        $this->artisan('ledger:documents-backlog', ['--tidy' => true, '--unskip-from' => 'offers.example.test'])->assertSuccessful();
        $this->assertSame(['new', null], [$offer->fresh()->status, $offer->fresh()->error]);
        $this->assertContains($message->id, DocumentsBacklog::travel(Carbon::now()->addDay()->toImmutable())->pluck('id'));
        $this->assertSame('you', AuditEvent::query()->where('action', 'documents.tidied')->latest('id')->first()->actor);
    }

    public function test_a_read_queued_before_a_label_passes_the_document_by(): void
    {
        $email = $this->email('Shop <news@mail.shop.example.test>', 'Offers', $this->longWork('offers'));
        $email->update(['status' => 'queued']);
        NotRead::mark($email, NotRead::NOT_WORK);

        app()->call([new ReadDocument($email->id, null, true), 'handle']);

        $this->assertSame(NotRead::STATUS, $email->fresh()->status);
        $this->assertCount(0, $this->ai->requests);
    }

    public function test_a_calendar_file_is_never_read_with_ai_nor_queued_by_the_backlog(): void
    {
        $email = $this->email('Sam <sam@acme-events.example.test>', 'Booking Confirmation - Acme Awards', $this->longWork('Acme Awards'));
        $this->kept($email, 'job_documents');
        $ics = $this->file($email, 'call.ics', 'text/calendar', $this->invite());
        $ics->update(['status' => 'new', 'error' => null]); // as if never labelled

        $this->assertNotContains($ics->id, DocumentsBacklog::work(Carbon::now()->addDay()->toImmutable())->pluck('id'));
        $this->actingAs(User::factory()->create());
        $this->post("/documents/{$ics->id}/read")->assertSessionHas('error');
        $this->assertCount(0, $this->ai->requests);
        $this->get("/documents/{$ics->id}")->assertInertia(fn ($page) => $page->where('document.invite', true));
    }

    public function test_the_start_date_must_be_a_real_date_and_the_reads_are_scheduled_daily(): void
    {
        $this->artisan('ledger:documents-backlog', ['--tidy' => true, '--start' => '2027-02-30'])->assertExitCode(2);
        $this->assertNull(Setting::get(DocumentsBacklog::SETTING));

        $event = collect(app(Schedule::class)->events())->first(fn (Event $e) => str_contains((string) $e->command, 'ledger:documents-backlog'));
        $this->assertNotNull($event);
        $this->assertSame('23 5 * * *', $event->expression);
        $this->assertSame('Europe/London', $event->timezone);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertFalse($event->filtersPass($this->app), 'Skipped while no start date is set');
        Setting::put(DocumentsBacklog::SETTING, '2027-01-01');
        $this->assertTrue($event->filtersPass($this->app));
    }
}
