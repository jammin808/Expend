<?php

namespace Tests\Feature\MailCalendar;

use App\Domain\Gmail\GmailChangeCheck;
use App\Domain\Gmail\GmailClient;
use App\Domain\Gmail\GmailHealth;
use App\Domain\Gmail\MailSieve;
use App\Domain\Invoices\InvoiceEmails;
use App\Domain\Jobs\PoRequests;
use App\Events\GoogleAccountChanged;
use App\Jobs\CheckGmail;
use App\Models\Client;
use App\Models\Document;
use App\Models\DocumentArrival;
use App\Models\GmailFlag;
use App\Models\GmailMessage;
use App\Models\Invoice;
use App\Models\InvoiceEmail;
use App\Models\MailCheck;
use App\Models\Opportunity;
use App\Models\PoRequest;
use App\Models\Setting;
use App\Models\User;
use App\Models\WorkJob;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Invoices\FakeGmail;
use Tests\TestCase;

/**
 * Stage M, M1: the hourly Gmail check (GmailChangeCheck), its keep rules (MailSieve), the Check now button and the
 * schedule. Every Gmail call goes to FakeGmail (Http::fake) with stray requests refused; Telegram is set up, so any
 * message sent to it would show.
 */
class GmailChangeCheckTest extends TestCase
{
    use RefreshDatabase;

    private FakeGmail $gmail;

    private Client $acme;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Sleep::fake();
        $this->gmail = FakeGmail::install();
        Setting::put('telegram_bot_token', '123:abc');
        Setting::put('telegram_chat_id', '42');
        $this->acme = Client::query()->create(['name' => 'Acme Events', 'billing_email' => 'Acme Accounts <accounts@acme-events.example.test>']);
        // A client contact on a free-mail address: the address counts, never the domain.
        Opportunity::query()->create(['status' => 'enquiry', 'title' => 'Acme summer show', 'client_id' => $this->acme->id, 'contact_email' => 'acme.events.crew.example.test@gmail.com',
            'source' => 'gmail', 'found_by' => 'rules', 'evidence' => [], 'fingerprint' => 'acme-contact', 'last_seen_at' => now()->subYear()]);
    }

    private function check(string $trigger = 'hourly', int $round = 0): ?MailCheck
    {
        return app(GmailChangeCheck::class)->run($trigger, $round);
    }

    /** The cursor at Gmail's point now: the next run reads only what arrives after. */
    private function startHere(): void
    {
        Setting::put('gmail_history_id', (string) $this->gmail->historyId);
    }

    private function noTelegram(): void
    {
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'api.telegram.org'));
    }

    /** @return list<string> the texts sent to Telegram */
    private function telegramTexts(): array
    {
        return Http::recorded(fn (Request $r) => str_contains($r->url(), 'api.telegram.org'))->map(fn ($pair) => (string) ($pair[0]->data()['text'] ?? ''))->values()->all();
    }

    // 1
    public function test_the_first_run_looks_back_fourteen_days_and_keeps_only_work_mail(): void
    {
        $client = $this->gmail->arrive('Acme Producer <producer@acme-events.example.test>', 'Crew for the arena');
        $this->gmail->arrive('Deals <news@shop.example.test>', 'This week only');
        $this->gmail->arrive('Acme Producer <producer@acme-events.example.test>', 'An old one', ['at' => now()->subDays(20)->timestamp]);
        $this->gmail->arrive(FakeGmail::ACCOUNT, 'Sent by you', ['labels' => ['SENT']]);
        $h = (string) $this->gmail->historyId;

        $run = $this->check();

        $this->assertSame(['GET profile'], $this->gmail->callsTo('profile'));
        $search = collect($this->gmail->calls)->first(fn ($c) => str_starts_with($c, 'GET messages?'));
        parse_str((string) parse_url($search, PHP_URL_QUERY), $q);
        $this->assertSame('newer_than:14d -in:sent -in:drafts -in:chats -in:spam -in:trash', $q['q']);
        $this->assertSame($h, Setting::get('gmail_history_id'));
        $this->assertSame(['done', 'search', 2, 1, 1, ['not_work' => 1], $h], [$run->status, $run->mode, $run->seen, $run->kept, $run->skipped, $run->skipped_by, $run->history_to]);
        $kept = GmailMessage::query()->sole();
        $this->assertSame([$client['id'], 'check', 'stored'], [$kept->message_id, $kept->search, $kept->status]);
        $this->assertNotNull($kept->document_id);
        $this->assertSame([], GmailChangeCheck::backlog());
        $this->noTelegram();
    }

    // 2
    public function test_sent_drafts_spam_and_your_own_mail_are_dropped_and_the_labelled_ones_never_fetched(): void
    {
        // When Gmail's change log does give labels (it "typically" gives only ids: the next test), they're used.
        $this->gmail->historyLabels = true;
        $this->startHere();
        $sent = $this->gmail->arrive('Alex Smith <'.FakeGmail::ACCOUNT.'>', 'PO 4471 for you', ['labels' => ['SENT']]);
        $draft = $this->gmail->arrive('Alex Smith <'.FakeGmail::ACCOUNT.'>', 'PO 4471 draft', ['labels' => ['DRAFT']]);
        $spam = $this->gmail->arrive('Prize <win@spam.example.test>', 'Purchase order attached', ['labels' => ['SPAM'], 'files' => ['po.pdf' => 'x']]);
        $own = $this->gmail->arrive('Alex Smith <'.FakeGmail::ACCOUNT.'>', 'Note to self: PO 4471', ['files' => ['po.pdf' => 'x']]);

        $run = $this->check();

        foreach ([$sent, $draft, $spam] as $m) {
            $this->assertSame([], $this->gmail->callsTo('messages/'.$m['id']), 'Never fetched: '.$m['id']);
        }
        $this->assertCount(1, $this->gmail->callsTo('messages/'.$own['id']), 'Your own mail is looked at (headers only), then dropped');
        // Your own sent mail and drafts aren't new email: not counted at all (Gmail logs every draft save).
        $this->assertSame(['done', 'history', 2, 0, ['spam' => 1, 'from_you' => 1]], [$run->status, $run->mode, $run->seen, $run->kept, $run->skipped_by]);
        $this->assertSame(0, GmailMessage::query()->count());
    }

    // 2a
    public function test_the_change_log_gives_only_ids_so_draft_saves_deleted_in_the_same_page_are_never_fetched(): void
    {
        $this->startHere();
        // You type a reply in Gmail: it's saved four times (each save a new message, the one before deleted), then sent.
        $draft = $this->gmail->writeDraft('t-arena', 'Re: Arena', 4);
        $saves = array_values(array_filter(array_keys($this->gmail->messages), fn ($id) => $id !== $this->gmail->drafts[$draft]));
        $sent = $this->gmail->sendByHand($draft);
        // An email gone from Gmail before the check looked (deleted for good, its deletion not yet in the log).
        $gone = $this->gmail->arrive('Deals <news@shop.example.test>', 'Gone already');
        unset($this->gmail->messages[$gone['id']]);
        $client = $this->gmail->arrive('Acme Producer <producer@acme-events.example.test>', 'Crew for the arena');

        $run = $this->check();

        $fetched = array_values(array_filter($this->gmail->calls, fn ($c) => str_starts_with($c, 'GET messages/')));
        $ids = array_map(fn ($c) => (string) strtok(substr($c, strlen('GET messages/')), '?'), $fetched);
        $this->assertSame([], array_values(array_intersect($ids, $saves)), 'The draft saves deleted later in the page are never fetched');
        $this->assertContains($sent['id'], $ids, 'The sent email is looked at (headers only), then dropped');
        $this->assertSame(['done', 'history', 1, 1, 0, null], [$run->status, $run->mode, $run->seen, $run->kept, $run->skipped, $run->skipped_by],
            'Only the client’s email is counted: your sent mail and an email that had gone aren’t new email');
        $this->assertSame([$client['id']], GmailMessage::query()->pluck('message_id')->all());
        // The change log is asked for added and deleted messages only.
        $history = $this->gmail->callsTo('history')[0];
        $this->assertStringContainsString('historyTypes=messageAdded&historyTypes=messageDeleted', $history);
    }

    // 2b
    public function test_headers_alone_then_parts_only_when_a_file_may_be_there(): void
    {
        $this->startHere();
        $stranger = 'Sam <sam@venue.example.test>';
        $plain = $this->gmail->arrive($stranger, 'Lunch?');
        $newsletter = $this->gmail->arrive('Deals <news@shop.example.test>', 'This week only', ['headers' => [
            'Content-Type' => 'multipart/alternative; boundary="b1"', 'List-Unsubscribe' => '<mailto:off@shop.example.test>']]);
        $pdf = $this->gmail->arrive($stranger, 'Plans', ['files' => ['Stage plan.pdf' => 'plan']]);
        $invite = $this->gmail->arrive($stranger, 'Invitation: Arena load-in', ['calendar' => "BEGIN:VCALENDAR\r\nEND:VCALENDAR"]);
        $outlook = $this->gmail->arrive($stranger, 'Load-in', ['headers' => ['Content-Type' => 'text/calendar; method=REQUEST', 'Content-Class' => 'urn:content-classes:calendarmessage']]);
        $client = $this->gmail->arrive('Acme Producer <producer@acme-events.example.test>', 'Arena', ['files' => ['Rider.pdf' => 'r']]);

        $run = $this->check();

        $formats = fn (array $m) => array_map(function (string $c) {
            parse_str((string) parse_url(substr($c, 4), PHP_URL_QUERY), $q);

            return $q['format'] ?? 'full';
        }, $this->gmail->callsTo('messages/'.$m['id']));
        // Headers only (20 units each): enough to judge, and nothing says a file may be there.
        $this->assertSame(['metadata'], $formats($plain));
        $this->assertSame(['metadata'], $formats($newsletter));
        // Headers say nothing, but a file may be there: its parts' names and types too (60); kept, it's then stored (raw).
        $this->assertSame(['metadata', 'full', 'raw'], $formats($pdf));
        $this->assertSame(['metadata', 'full', 'raw'], $formats($invite));
        // An invitation sent as the email itself (Outlook) is known from its headers.
        $this->assertSame(['metadata', 'raw'], $formats($outlook));
        // Kept on its headers (a client): its parts aren't read before it's stored.
        $this->assertSame(['metadata', 'raw'], $formats($client));
        $this->assertSame(4, $run->kept);
        $this->assertEquals([$pdf['id'] => 'attachment', $invite['id'] => 'invite', $outlook['id'] => 'invite', $client['id'] => 'client'],
            DocumentArrival::query()->whereIn('external_id', [$pdf['id'], $invite['id'], $outlook['id'], $client['id']])->pluck('reason', 'external_id')->all());
        $this->assertSame(['not_work' => 2], $run->skipped_by);

        // A header read is billed at 20 units, a read with parts at 60.
        $this->gmail->calls = [];
        GmailClient::meta($plain['id']);
        $this->assertSame(20, $this->gmail->units());
        GmailClient::meta($plain['id'], true);
        $this->assertSame(80, $this->gmail->units());
    }

    // 2c
    public function test_an_invitation_found_when_the_email_is_stored_is_kept_as_one(): void
    {
        $this->startHere();
        // Kept on its headers (a client, PO words): its parts are read only when it's stored, and say it's an invitation.
        $client = $this->gmail->arrive('Acme Producer <producer@acme-events.example.test>', 'Arena load-in', ['calendar' => "BEGIN:VCALENDAR\r\nEND:VCALENDAR"]);
        $po = $this->gmail->arrive('Sam <sam@venue.example.test>', 'PO 4471: load-in call', ['files' => ['invite.ics' => "BEGIN:VCALENDAR\r\nEND:VCALENDAR"]]);
        $plain = $this->gmail->arrive('Acme Producer <producer@acme-events.example.test>', 'Rider', ['files' => ['Rider.pdf' => 'r']]);

        $this->check();

        $this->assertEquals([$client['id'] => 'invite', $po['id'] => 'invite', $plain['id'] => 'client'],
            DocumentArrival::query()->whereIn('external_id', [$client['id'], $po['id'], $plain['id']])->pluck('reason', 'external_id')->all());
    }

    /** @return array<string, array{0:string, 1:?string}> case => [what's set up, the reason kept (null: skipped)] */
    public static function keepCases(): array
    {
        return [
            'client domain' => ['client_domain', 'client'],
            'free-mail client address' => ['client_free_mail', 'client'],
            'PO in the subject' => ['po_subject', 'po_words'],
            'po inside report is not PO' => ['report', null],
            'purchase order' => ['purchase_order', 'po_words'],
            'a PDF' => ['pdf', 'attachment'],
            'a .docx' => ['docx', 'attachment'],
            'invoice thread' => ['invoice_thread', 'invoice_thread'],
            'reply to an invoice by Message-ID' => ['invoice_reply', 'invoice_thread'],
            'enquiry thread' => ['enquiry_thread', 'enquiry'],
            'job thread' => ['job_thread', 'job_email'],
            'Needs you thread' => ['needs_you', 'needs_you'],
            'remittance words' => ['remittance', 'remittance'],
            'an inline invitation' => ['calendar', 'invite'],
            'an invite.ics attachment' => ['ics', 'invite'],
            'Fwd: from your own address' => ['forward', 'you_forwarded'],
            'your own address without Fwd:' => ['own', null],
        ];
    }

    // 3 (and 3a: the enquiry thread is found through the opportunity's documents, its thread_key being subject:…)
    #[DataProvider('keepCases')]
    public function test_each_keep_reason(string $case, ?string $reason): void
    {
        $this->startHere();
        $stranger = 'Sam <sam@venue.example.test>';
        $message = match ($case) {
            'client_domain' => $this->gmail->arrive('Acme Producer <producer@acme-events.example.test>', 'Arena next week'),
            'client_free_mail' => $this->gmail->arrive('Acme Crew <Acme.Events.Crew.Example.Test@gmail.com>', 'Arena next week'),
            'po_subject' => $this->gmail->arrive($stranger, 'PO 4471 for the arena'),
            'report' => $this->gmail->arrive($stranger, 'Your weekly report'),
            'purchase_order' => $this->gmail->arrive($stranger, 'Your Purchase Order is ready'),
            'pdf' => $this->gmail->arrive($stranger, 'Plans', ['files' => ['Stage plan.pdf' => 'plan']]),
            'docx' => $this->gmail->arrive($stranger, 'Crew list', ['files' => ['Crew list.docx' => 'list']]),
            'invoice_thread' => $this->gmail->arrive($stranger, 'Re: Invoice', ['thread' => $this->invoiceThread()]),
            'invoice_reply' => $this->gmail->arrive($stranger, 'Re: Invoice', ['headers' => ['In-Reply-To' => '<inv-0042@alexsmith.example.test>', 'References' => '<other@x.example.test> <INV-0042@alexsmith.example.test>']])
                + ['_' => $this->invoiceThread()],
            'enquiry_thread' => $this->gmail->arrive($stranger, 'Re: Are you free?', ['thread' => $this->enquiryThread()]),
            'job_thread' => $this->gmail->arrive($stranger, 'Re: Get-in times', ['thread' => $this->jobThread()]),
            'needs_you' => $this->gmail->arrive($stranger, 'Re: Hello', ['thread' => $this->needsYouThread()]),
            'remittance' => $this->gmail->arrive('Payments <payments@bank.example.test>', 'Remittance advice 0099'),
            'calendar' => $this->gmail->arrive($stranger, 'Invitation: Arena load-in', ['calendar' => "BEGIN:VCALENDAR\r\nEND:VCALENDAR"]),
            'ics' => $this->gmail->arrive($stranger, 'Load-in', ['files' => ['invite.ics' => "BEGIN:VCALENDAR\r\nEND:VCALENDAR"]]),
            'forward' => $this->gmail->arrive('Alex Smith <'.FakeGmail::ACCOUNT.'>', 'Fwd: crew call for Saturday'),
            'own' => $this->gmail->arrive('Alex Smith <'.FakeGmail::ACCOUNT.'>', 'crew call for Saturday'),
        };

        // The sieve's rule on the email's headers and parts (the check reads the parts only when the headers say
        // nothing and the email may carry a file: test_headers_alone_then_parts_only_when_a_file_may_be_there).
        $verdict = MailSieve::forRun()->reason(GmailClient::meta($message['id'], true));
        $this->assertSame($reason ?? ($case === 'own' ? 'from_you' : 'not_work'), $verdict['reason']);
        $this->assertSame($reason !== null, $verdict['keep']);

        $run = $this->check();
        $this->assertSame([$reason !== null ? 1 : 0, $reason !== null ? 0 : 1], [$run->kept, $run->skipped]);
        $this->assertSame($reason !== null, GmailMessage::query()->where('message_id', $message['id'])->where('search', 'check')->exists());
    }

    private function invoiceThread(): string
    {
        $invoice = Invoice::query()->create(['status' => 'issued', 'number' => 'INV-0042', 'client_id' => $this->acme->id, 'currency' => 'GBP', 'total_minor' => 65000,
            'bill_to_name' => 'Acme Events', 'bill_to_email' => 'invoices@acme-events.example.test', 'message_id' => '<INV-0042@alexsmith.example.test>']);
        InvoiceEmail::query()->create(['invoice_id' => $invoice->id, 'kind' => 'invoice', 'route' => 'gmail', 'status' => 'sent', 'gmail_thread_id' => 'tINV',
            'rfc_message_id' => '<sent-0042@mail.example.test>']);

        return 'tINV';
    }

    private function enquiryThread(): string
    {
        $doc = $this->document([]);
        GmailMessage::query()->create(['message_id' => 'old-enquiry', 'thread_id' => 'tENQ', 'search' => 'opportunities', 'status' => 'stored', 'document_id' => $doc->id]);
        Opportunity::query()->create(['status' => 'enquiry', 'title' => 'Arena load-in', 'thread_key' => 'subject:arena load-in', 'source' => 'gmail', 'found_by' => 'rules',
            'evidence' => [['type' => 'document', 'id' => $doc->id]], 'fingerprint' => 'enq', 'last_seen_at' => now()->subDays(3)]);

        return 'tENQ';
    }

    private function jobThread(): string
    {
        $job = WorkJob::query()->create(['title' => 'Arena load-in', 'client_id' => $this->acme->id, 'starts_on' => now()->addWeek()->toDateString(), 'ends_on' => now()->addWeek()->toDateString()]);
        $doc = $this->document(['work_job_id' => $job->id]);
        GmailMessage::query()->create(['message_id' => 'old-job', 'thread_id' => 'tJOB', 'search' => 'job', 'status' => 'stored', 'document_id' => $doc->id]);

        return 'tJOB';
    }

    private function needsYouThread(): string
    {
        GmailFlag::query()->create(['message_id' => 'flagged', 'thread_id' => 'tNY', 'todo_keys' => ['doc:1'], 'labelled_at' => now()->subDay()]);
        GmailFlag::query()->create(['message_id' => 'was-flagged', 'thread_id' => 'tOFF', 'todo_keys' => ['doc:2'], 'labelled_at' => now()->subDays(3), 'unlabelled_at' => now()->subDay()]);

        return 'tNY';
    }

    private function document(array $fields): Document
    {
        static $n = 0;
        $n++;

        return Document::query()->create($fields + ['source' => 'gmail', 'original_name' => "old{$n}.eml", 'mime' => 'message/rfc822', 'sha256' => hash('sha256', 'old'.$n.microtime()),
            'stored_path' => 'x', 'received_at' => now()->subDays(5), 'kind' => 'email', 'status' => 'read']);
    }

    public function test_a_thread_no_longer_labelled_needs_you_is_not_a_reason_on_its_own(): void
    {
        $this->needsYouThread();
        $this->startHere();
        $m = $this->gmail->arrive('Sam <sam@venue.example.test>', 'Re: Hello', ['thread' => 'tOFF']);

        $this->assertSame(['keep' => false, 'reason' => 'not_work'], MailSieve::forRun()->reason(GmailClient::meta($m['id'])));
    }

    // 4
    public function test_promotions_with_a_pdf_are_skipped_but_a_client_in_promotions_is_kept(): void
    {
        $this->startHere();
        $promo = $this->gmail->arrive('Deals <news@shop.example.test>', 'Catalogue', ['labels' => ['INBOX', 'CATEGORY_PROMOTIONS'], 'files' => ['catalogue.pdf' => 'x']]);
        $client = $this->gmail->arrive('Acme News <news@acme-events.example.test>', 'Our season', ['labels' => ['INBOX', 'CATEGORY_PROMOTIONS']]);

        $run = $this->check();

        $this->assertSame([1, 1, ['promotions' => 1]], [$run->kept, $run->skipped, $run->skipped_by]);
        $this->assertSame([$client['id']], GmailMessage::query()->pluck('message_id')->all());
        $this->assertFalse(GmailMessage::query()->where('message_id', $promo['id'])->exists());
    }

    // 5
    public function test_skipped_mail_leaves_no_row_only_counts(): void
    {
        $this->startHere();
        $skipped = $this->gmail->arrive('Deals <news@shop.example.test>', 'This week only');

        $run = $this->check();

        $this->assertSame([0, 0, 0], [Document::query()->count(), GmailMessage::query()->count(), DocumentArrival::query()->count()]);
        $this->assertSame([1, 0, 1, ['not_work' => 1]], [$run->seen, $run->kept, $run->skipped, $run->skipped_by]);
        $this->assertStringNotContainsString('"'.$skipped['id'].'"', json_encode(MailCheck::query()->get()->toArray()).json_encode(Setting::query()->get()->toArray()),
            'A skipped email’s id is never kept');
    }

    // 6
    public function test_a_cursor_gmail_no_longer_keeps_falls_back_to_the_last_fourteen_days_in_the_same_run(): void
    {
        Setting::put('gmail_history_id', '500');
        $this->gmail->historyFloor = 900;
        $client = $this->gmail->arrive('Acme Producer <producer@acme-events.example.test>', 'Crew for the arena');

        $run = $this->check();

        $this->assertCount(1, $this->gmail->callsTo('history'));
        $this->assertCount(1, $this->gmail->callsTo('profile'));
        $this->assertSame(['done', 'search', '500', (string) $this->gmail->historyId, 1], [$run->status, $run->mode, $run->history_from, $run->history_to, $run->kept]);
        $this->assertSame((string) $this->gmail->historyId, Setting::get('gmail_history_id'));
        $this->assertTrue(GmailMessage::query()->where('message_id', $client['id'])->exists());
    }

    // 7
    public function test_gmail_busy_on_page_two_keeps_the_cursor_at_the_last_record_read_and_the_next_run_carries_on(): void
    {
        $this->startHere();
        $this->gmail->historyPageSize = 1;
        $first = $this->gmail->arrive('Acme Producer <producer@acme-events.example.test>', 'One');
        $second = $this->gmail->arrive('Acme Producer <producer@acme-events.example.test>', 'Two');
        $third = $this->gmail->arrive('Acme Producer <producer@acme-events.example.test>', 'Three');
        $pages = 0;
        $this->gmail->before = function ($request, string $path) use (&$pages) {
            if ($path === 'history' && ++$pages === 2) {
                $this->gmail->failNext(429, 'history', 3); // the first try and both tries again
            }
        };

        $run = $this->check();

        $this->assertSame('partial', $run->status);
        $this->assertSame($this->gmail->history[0]['id'], Setting::get('gmail_history_id'), 'The cursor is at the last record read');
        $this->assertSame([$first['id']], array_column(GmailChangeCheck::backlog(), 'id'), 'Kept, waiting to be fetched');
        $this->assertNull(InvoiceEmails::cantSee(), 'Gmail busy is not "can’t see Gmail"');

        $this->gmail->before = null;
        $next = $this->check('more', 1);

        $this->assertSame('done', $next->status);
        $this->assertSame((string) $this->gmail->historyId, Setting::get('gmail_history_id'));
        $this->assertEqualsCanonicalizing([$first['id'], $second['id'], $third['id']], GmailMessage::query()->pluck('message_id')->all());
        $this->assertSame(3, Document::query()->whereNull('parent_id')->count(), 'No document twice');
    }

    // 8
    public function test_google_ending_the_connection_makes_the_run_blind_without_a_telegram_message(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-03-01 12:05', 'Europe/London')); // outside quiet hours
        $this->startHere();
        Setting::put('gmail_access_token', null);
        $this->gmail->revoked = true;
        $this->gmail->arrive('Acme Producer <producer@acme-events.example.test>', 'Crew');
        $cursor = Setting::get('gmail_history_id');

        $run = $this->check();

        $this->assertSame('blind', $run->status);
        $this->assertStringContainsString('Reconnect Google', (string) $run->error);
        $this->assertNull(Setting::get('gmail_refresh_token'));
        $this->assertSame('Google ended the connection', InvoiceEmails::cantSee()['why']);
        $this->assertSame($cursor, Setting::get('gmail_history_id'));
        // Nothing from Google's sign-in itself: the only message is the check's once-only one (M7), outside quiet hours.
        $this->assertSame([GmailHealth::message()], $this->telegramTexts());
        $this->assertStringStartsWith('Expend can’t see your Gmail since', $this->telegramTexts()[0]);
    }

    // 9
    public function test_a_refusal_makes_the_run_blind_and_leaves_the_cursor(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-03-01 12:05', 'Europe/London')); // outside quiet hours
        $this->startHere();
        $cursor = Setting::get('gmail_history_id');
        $this->gmail->arrive('Acme Producer <producer@acme-events.example.test>', 'Crew');
        $this->gmail->failNext(403, 'history');

        $run = $this->check();

        $this->assertSame('blind', $run->status);
        $this->assertSame($cursor, Setting::get('gmail_history_id'));
        $this->assertStringContainsString('insufficient authentication scopes', InvoiceEmails::cantSee()['why']);
        $this->assertSame(0, GmailMessage::query()->count());
        $this->assertCount(1, $this->telegramTexts(), 'Said once, by the check (M7)');

        // Gmail answers again: "can't see Gmail" ends.
        $this->check();
        $this->assertNull(InvoiceEmails::cantSee());
    }

    // 10
    public function test_six_pages_stop_at_five_and_a_run_with_work_left_queues_a_follow_up(): void
    {
        Queue::fake();
        $this->startHere();
        $this->gmail->historyPageSize = 1;
        foreach (range(1, 6) as $i) {
            $this->gmail->arrive('Alex Smith <'.FakeGmail::ACCOUNT.'>', 'Sent '.$i, ['labels' => ['SENT']]);
        }

        $run = $this->check();

        $this->assertCount(5, $this->gmail->callsTo('history'));
        $this->assertSame($this->gmail->history[4]['id'], Setting::get('gmail_history_id'));
        $this->assertSame(['partial', 0], [$run->status, $run->seen], 'Your own sent mail isn’t counted as new');
        Queue::assertPushed(CheckGmail::class, fn (CheckGmail $job) => [$job->trigger, $job->round, $job->delay] === ['more', 1, GmailChangeCheck::FOLLOW_UP_DELAY]);

        // The fifth follow-up queues none.
        Setting::put('gmail_history_id', (string) (1000));
        $this->check('more', GmailChangeCheck::FOLLOW_UPS);
        Queue::assertPushed(CheckGmail::class, 1);
    }

    public function test_the_deadline_stops_at_the_safe_cursor(): void
    {
        $this->startHere();
        $this->gmail->historyPageSize = 1;
        $one = $this->gmail->arrive('Acme Producer <producer@acme-events.example.test>', 'One');
        $this->gmail->arrive('Acme Producer <producer@acme-events.example.test>', 'Two');
        $pages = 0;
        $this->gmail->before = function ($request, string $path) use (&$pages) {
            if ($path === 'history' && ++$pages === 2) {
                $this->travel(GmailChangeCheck::DEADLINE_SECONDS + 1)->seconds();
            }
        };

        $run = $this->check();

        $this->assertSame('partial', $run->status);
        $this->assertSame($this->gmail->history[0]['id'], Setting::get('gmail_history_id'), 'Only the record looked at is passed');
        $this->assertSame([$one['id']], array_column(GmailChangeCheck::backlog(), 'id'), 'Past 30 seconds nothing more is fetched');
    }

    public function test_keeping_stops_at_thirty_seconds(): void
    {
        $this->startHere();
        $ids = [];
        foreach (range(1, 3) as $i) {
            $ids[] = $this->gmail->arrive('Acme Producer <producer@acme-events.example.test>', 'Mail '.$i)['id'];
        }
        $this->startHere();
        Setting::put('gmail_check_backlog', array_map(fn ($id) => ['id' => $id, 'reason' => 'client', 'check' => null], $ids));
        $this->gmail->before = function (Request $request, string $path) use ($ids) {
            if ($path === 'messages/'.$ids[0]) {
                $this->travel(GmailChangeCheck::KEEP_UNTIL_SECONDS + 1)->seconds();
            }
        };

        $run = $this->check();

        $this->assertSame([$ids[0]], GmailMessage::query()->pluck('message_id')->all());
        $this->assertSame([$ids[1], $ids[2]], array_column(GmailChangeCheck::backlog(), 'id'));
        $this->assertSame('partial', $run->status);
    }

    public function test_the_waiting_list_drains_fifteen_a_run(): void
    {
        $ids = [];
        foreach (range(1, 20) as $i) {
            $ids[] = $this->gmail->arrive('Acme Producer <producer@acme-events.example.test>', 'Mail '.$i)['id'];
        }
        $this->startHere();
        Setting::put('gmail_check_backlog', array_map(fn ($id) => ['id' => $id, 'reason' => 'client', 'check' => null], $ids));

        $this->assertSame('partial', $this->check()->status);
        $this->assertSame(GmailChangeCheck::KEEP_PER_RUN, GmailMessage::query()->count());
        $this->assertSame(array_slice($ids, 15), array_column(GmailChangeCheck::backlog(), 'id'), 'Oldest first');

        $this->assertSame('done', $this->check('more', 1)->status);
        $this->assertSame(20, GmailMessage::query()->where('search', 'check')->where('status', 'stored')->count());
        $this->assertSame([], GmailChangeCheck::backlog());
    }

    public function test_a_record_with_several_emails_near_a_full_waiting_list_loses_none(): void
    {
        // 199 emails wait to be fetched; keeping stops at once (the first fetch takes 31 s).
        $waiting = [];
        foreach (range(1, 199) as $i) {
            $waiting[] = ['id' => $this->gmail->arrive('Acme Producer <producer@acme-events.example.test>', 'Old '.$i)['id'], 'reason' => 'client', 'check' => null];
        }
        $this->startHere();
        Setting::put('gmail_check_backlog', $waiting);
        // One change-log record with five new client emails (an import, or a batch delivery).
        $ids = [];
        foreach (range(1, 5) as $i) {
            $ids[] = $this->gmail->arrive('Acme Producer <producer@acme-events.example.test>', 'New '.$i)['id'];
        }
        $records = array_splice($this->gmail->history, -5);
        $this->gmail->history[] = ['id' => end($records)['id'], 'messages' => array_merge(...array_column($records, 'messages'))];
        $first = $waiting[0]['id'];
        $this->gmail->before = function (Request $request, string $path) use ($first) {
            if ($path === 'messages/'.$first) {
                $this->travel(GmailChangeCheck::KEEP_UNTIL_SECONDS + 1)->seconds();
            }
        };

        $run = $this->check();

        $this->assertSame('partial', $run->status);
        $this->assertSame((string) $this->gmail->historyId, Setting::get('gmail_history_id'), 'The cursor moved past the record');
        $backlog = array_column(GmailChangeCheck::backlog(), 'id');
        $this->assertSame([], array_values(array_diff($ids, $backlog)), 'Every email the cursor moved past is still waiting');
        $this->assertCount(203, $backlog, 'A few over the 200: reading the change log waits until it drains');

        // The next run fetches fifteen first, then has room to read the change log again.
        $this->gmail->before = null;
        $newest = $this->gmail->arrive('Acme Producer <producer@acme-events.example.test>', 'Newest')['id'];
        $this->check('more', 1);
        $this->assertSame((string) $this->gmail->historyId, Setting::get('gmail_history_id'));
        $backlog = array_column(GmailChangeCheck::backlog(), 'id');
        $this->assertCount(203 - GmailChangeCheck::KEEP_PER_RUN + 1, $backlog);
        $this->assertSame([], array_values(array_diff([...$ids, $newest], $backlog)));
    }

    public function test_a_hung_gmail_keeps_the_run_within_its_fifty_seconds_and_loses_nothing(): void
    {
        $this->freezeTime();
        $this->startHere();
        $cursor = Setting::get('gmail_history_id');
        $one = $this->gmail->arrive('Acme Producer <producer@acme-events.example.test>', 'One');
        // Gmail stops answering once the run asks for the email: each try waits out its whole timeout.
        $this->gmail->before = function (Request $request, string $path) {
            if (str_starts_with($path, 'messages/')) {
                $this->gmail->hangs = true;
            }
        };
        $started = CarbonImmutable::now();

        $run = $this->check();

        $took = (int) $started->diffInSeconds(CarbonImmutable::now());
        $this->assertLessThanOrEqual(GmailChangeCheck::DEADLINE_SECONDS, $took, "The run took {$took} s (the job is stopped at 90 s)");
        $this->assertSame(['partial', 'Gmail didn’t answer'], [$run->status, $run->error]);
        $this->assertSame([30, 20], array_slice($this->gmail->timeouts, -2), 'The second try waits only the time left; no third');
        $this->assertSame($cursor, Setting::get('gmail_history_id'), 'The cursor stays before the email');

        // Gmail answers again: the next run keeps it.
        $this->gmail->hangs = false;
        $this->gmail->before = null;
        $this->assertSame('done', $this->check('more', 1)->status);
        $this->assertSame([$one['id']], GmailMessage::query()->pluck('message_id')->all());
    }

    // 11
    public function test_a_second_run_while_one_is_going_does_nothing(): void
    {
        $this->startHere();
        $lock = Cache::lock(GmailChangeCheck::LOCK, 300);
        $this->assertTrue($lock->get());

        $this->assertNull($this->check());

        $this->assertSame([], $this->gmail->calls);
        Http::assertSentCount(0);
        $this->assertSame(0, MailCheck::query()->count());
        $lock->release();
    }

    // 12
    public function test_a_run_that_stopped_part_way_is_marked_failed_by_the_next(): void
    {
        $this->startHere();
        $stale = MailCheck::query()->create(['trigger' => 'hourly', 'status' => 'running', 'started_at' => now()->subMinutes(11)]);
        $recent = MailCheck::query()->create(['trigger' => 'button', 'status' => 'running', 'started_at' => now()->subMinutes(2)]);

        $this->check();

        $this->assertSame(['failed', 'Stopped before it finished'], [$stale->fresh()->status, $stale->fresh()->error]);
        $this->assertSame('running', $recent->fresh()->status);
        $this->assertSame($stale->started_at->toDateTimeString(), $stale->fresh()->started_at->toDateTimeString(), 'Its start time is unchanged');
    }

    // 13
    public function test_an_email_kept_by_another_job_at_the_same_moment_is_kept_once(): void
    {
        $this->startHere();
        $a = $this->gmail->arrive('Acme Producer <producer@acme-events.example.test>', 'One');
        $b = $this->gmail->arrive('Acme Producer <producer@acme-events.example.test>', 'Two');
        // a: another job keeps it while this one downloads it.
        $this->gmail->before = function (Request $request, string $path) use ($a) {
            if ($path === 'messages/'.$a['id'] && str_contains($request->url(), 'format=raw')) {
                DB::table('gmail_messages')->insert(['message_id' => $a['id'], 'search' => 'job', 'status' => 'stored', 'created_at' => now(), 'updated_at' => now()]);
            }
        };
        // b: another job keeps it between this one looking and writing.
        $raced = false;
        GmailMessage::creating(function (GmailMessage $m) use ($b, &$raced) {
            if ($m->message_id === $b['id'] && ! $raced) {
                $raced = true;
                DB::table('gmail_messages')->insert(['message_id' => $b['id'], 'search' => 'job', 'status' => 'stored', 'created_at' => now(), 'updated_at' => now()]);
            }
        });

        $run = $this->check();

        $this->assertTrue($raced);
        $this->assertSame('done', $run->status);
        $this->assertSame(1, GmailMessage::query()->where('message_id', $a['id'])->count());
        // In the app the other job's row is already saved and Laravel's updateOrCreate finds it; here the test's whole
        // run is one transaction, so the row added inside the insert's savepoint goes with it: at most one either way.
        $this->assertLessThanOrEqual(1, GmailMessage::query()->where('message_id', $b['id'])->count());
        $this->assertSame([], GmailChangeCheck::backlog(), 'Not put back on the waiting list');
    }

    // 14
    public function test_another_google_account_starts_the_check_again(): void
    {
        Setting::put('gmail_history_id', '1234');
        Setting::put('gmail_check_backlog', [['id' => 'g1', 'reason' => 'client', 'check' => null]]);
        Setting::put('gmail_needs_you_label_id', 'Label_1');
        Setting::put('gmail_label_id', 'Label_2');
        Cache::put(GmailChangeCheck::FALLBACK_KEY, ['h' => '99', 'token' => '100', 'offset' => 3, 'pages' => 1]);
        $flag = GmailFlag::query()->create(['message_id' => 'm1', 'thread_id' => 't1', 'todo_keys' => ['doc:1'], 'labelled_at' => now()->subDay()]);

        GoogleAccountChanged::dispatch('alex@example.test', 'alex.smith@example.test');

        $this->assertSame([null, [], null, null], [Setting::get('gmail_history_id'), Setting::get('gmail_check_backlog'), Setting::get('gmail_needs_you_label_id'), Setting::get('gmail_label_id')]);
        $this->assertNull(Cache::get(GmailChangeCheck::FALLBACK_KEY));
        $this->assertNotNull($flag->fresh()->unlabelled_at);
    }

    public function test_a_new_google_account_closes_the_old_accounts_po_request_without_calling_it_deleted(): void
    {
        $job = WorkJob::query()->create(['title' => 'Spring Gala', 'client_id' => $this->acme->id, 'starts_on' => now()->addDays(20)->toDateString(),
            'ends_on' => now()->addDays(20)->toDateString(), 'status' => 'booked']);
        $row = PoRequest::query()->create(['work_job_id' => $job->id, 'to_address' => 'producer@acme-events.example.test', 'subject' => 'PO for Spring Gala',
            'status' => 'drafted', 'gmail_draft_id' => 'r-old-account', 'draft_message_id' => 'm-old', 'drafted_at' => now()->subDay()]);
        $sent = PoRequest::query()->create(['work_job_id' => $job->id, 'to_address' => 'producer@acme-events.example.test', 'subject' => 'PO for Spring Gala',
            'status' => 'sent', 'drafted_at' => now()->subDays(9), 'sent_at' => now()->subDays(8)]);
        Setting::put('gmail_account', 'alex.work@example.test');

        GoogleAccountChanged::dispatch(FakeGmail::ACCOUNT, 'alex.work@example.test');
        $this->check();

        $this->assertSame(['old_account', 'sent'], [$row->fresh()->status, $sent->fresh()->status]);
        $this->assertNull(PoRequests::open($job->id), 'The job can be asked for again from the new account');
        $this->assertSame([], $this->gmail->callsTo('drafts/r-old-account'), 'The old account’s draft isn’t looked for');
        $this->assertFalse(DB::table('audit_events')->where('action', 'job.po_request_deleted')->exists(), 'Never “deleted from your drafts”');
    }

    public function test_a_look_back_cut_short_carries_on_from_where_it_stopped(): void
    {
        foreach (range(1, 4) as $i) {
            $this->gmail->arrive('Acme Producer <producer@acme-events.example.test>', 'Mail '.$i, ['at' => now()->subHours(10 - $i)->timestamp]);
        }
        $h = (string) $this->gmail->historyId;
        $seen = 0;
        $this->gmail->before = function (Request $request, string $path) use (&$seen) {
            if (str_starts_with($path, 'messages/') && str_contains($request->url(), 'fields=') && ++$seen === 2) {
                $this->travel(GmailChangeCheck::DEADLINE_SECONDS + 1)->seconds();
            }
        };

        $first = $this->check();

        $this->assertSame(['partial', 'search', 2], [$first->status, $first->mode, $first->kept]);
        $this->assertNull(Setting::get('gmail_history_id'), 'No cursor until the look-back is done');

        $this->gmail->before = null;
        $this->travelBack();
        $second = $this->check('more', 1);

        $this->assertSame(['done', 'search', 2], [$second->status, $second->mode, $second->kept]);
        $this->assertSame($h, Setting::get('gmail_history_id'), 'The point taken before the look-back started');
        $this->assertCount(1, $this->gmail->callsTo('profile'));
        $this->assertSame(4, GmailMessage::query()->count());
    }

    public function test_not_connected_or_without_gmail_permission_is_a_blind_run_with_no_gmail_call(): void
    {
        Setting::put('gmail_refresh_token', null);
        $run = $this->check();
        $this->assertSame(['blind', 'Gmail isn’t connected'], [$run->status, $run->error]);

        Setting::put('gmail_refresh_token', 'rt');
        Setting::put('gmail_scopes', []);
        Setting::put('google_scopes', ['https://www.googleapis.com/auth/calendar.readonly']);
        $run = $this->check();
        $this->assertSame(['blind', 'Gmail permission missing'], [$run->status, $run->error]);

        $this->assertSame([], $this->gmail->calls);
        $this->assertNull(InvoiceEmails::cantSee());
    }

    public function test_rows_older_than_ninety_days_are_deleted(): void
    {
        $this->startHere();
        $old = MailCheck::query()->create(['trigger' => 'hourly', 'status' => 'done', 'started_at' => now()->subDays(91), 'finished_at' => now()->subDays(91)]);
        $kept = MailCheck::query()->create(['trigger' => 'hourly', 'status' => 'done', 'started_at' => now()->subDays(89), 'finished_at' => now()->subDays(89)]);

        $this->check();

        $this->assertNull($old->fresh());
        $this->assertNotNull($kept->fresh());
    }

    // 15
    public function test_check_now(): void
    {
        Queue::fake();
        $this->actingAs(User::factory()->create());

        Setting::put('gmail_refresh_token', null);
        $this->from('/settings/integrations')->post('/settings/gmail/check')
            ->assertRedirect('/settings/integrations')->assertSessionHas('error', 'Gmail isn’t connected: press Reconnect Google in Settings › Integrations.');
        Queue::assertNothingPushed();

        Setting::put('gmail_refresh_token', 'rt');
        $this->post('/settings/gmail/check')->assertSessionHas('success', 'Checking your Gmail now. The result shows here in a minute or two.');
        Queue::assertPushed(CheckGmail::class, fn (CheckGmail $job) => [$job->trigger, $job->round] === ['button', 0]);

        MailCheck::query()->create(['trigger' => 'button', 'status' => 'running', 'started_at' => now()->subMinute()]);
        $this->post('/settings/gmail/check')->assertSessionHas('success', 'Expend is already checking your Gmail. The result shows here in a minute or two.');
        Queue::assertPushed(CheckGmail::class, 1);
        $this->getJson('/settings/gmail/check')->assertOk()->assertJson(['running' => true, 'last' => null]);

        foreach (range(4, 6) as $i) {
            $this->post('/settings/gmail/check')->assertRedirect();
        }
        $this->post('/settings/gmail/check')->assertStatus(429);
        $this->assertSame([], $this->gmail->calls, 'Pressing only queues the check');
    }

    public function test_check_now_while_a_follow_up_waits_is_queued(): void
    {
        Queue::fake();
        $this->actingAs(User::factory()->create());
        // The last run had work left: its follow-up is queued for two minutes' time.
        MailCheck::query()->create(['trigger' => 'hourly', 'status' => 'partial', 'started_at' => now()->subSeconds(55), 'finished_at' => now()->subSeconds(5)]);
        CheckGmail::dispatch('more', 1)->delay(GmailChangeCheck::FOLLOW_UP_DELAY);
        Queue::assertPushed(CheckGmail::class, 1);

        $this->from('/settings/integrations')->post('/settings/gmail/check')
            ->assertSessionHas('success', 'Checking your Gmail now. The result shows here in a minute or two.');
        Queue::assertPushed(CheckGmail::class, fn (CheckGmail $job) => $job->trigger === 'button');

        // Pressed again before it runs: still the one press waiting.
        $this->post('/settings/gmail/check')->assertSessionHas('success');
        Queue::assertPushed(CheckGmail::class, 2);
    }

    public function test_the_settings_page_shows_the_last_check(): void
    {
        $this->actingAs(User::factory()->create());
        MailCheck::query()->create(['trigger' => 'hourly', 'status' => 'done', 'mode' => 'history', 'seen' => 23, 'kept' => 2, 'skipped' => 21,
            'started_at' => now()->subMinutes(30), 'finished_at' => now()->subMinutes(29)]);

        $this->get('/settings/integrations')->assertInertia(fn ($page) => $page
            ->where('gmail.check.running', false)
            ->where('gmail.check.can_check', true)
            ->where('gmail.check.last.seen', 23)->where('gmail.check.last.kept', 2)->where('gmail.check.last.skipped', 21)
            ->where('gmail.check.last.status', 'done')
            ->where('gmail.check.waiting', 0));
    }

    // 16
    public function test_the_schedule_queues_the_check_at_eleven_past_each_hour_and_makes_no_gmail_call(): void
    {
        Queue::fake();
        $event = collect(app(Schedule::class)->events())->first(fn (Event $e) => $e instanceof CallbackEvent && $e->description === 'gmail-check');
        $this->assertNotNull($event);
        $this->assertSame(['11 * * * *', true], [$event->expression, $event->withoutOverlapping]);

        $event->run(app());

        Queue::assertPushed(CheckGmail::class, fn (CheckGmail $job) => [$job->trigger, $job->round] === ['hourly', 0]);
        Http::assertNothingSent();
        $this->assertSame([], $this->gmail->calls);
    }

    public function test_the_job_is_unique_and_runs_the_check_as_the_system(): void
    {
        $job = new CheckGmail('button');
        $this->assertSame(['gmail-check-button', 1, 90, 900], [$job->uniqueId(), $job->tries, $job->timeout, $job->uniqueFor]);
        $this->assertSame(['gmail-check', 'gmail-check'], [(new CheckGmail('hourly'))->uniqueId(), (new CheckGmail('more', 2))->uniqueId()]);
        $this->startHere();
        $this->gmail->arrive('Acme Producer <producer@acme-events.example.test>', 'Crew');

        app()->call([$job, 'handle']);

        $run = MailCheck::query()->sole();
        $this->assertSame(['button', 'done', 1], [$run->trigger, $run->status, $run->kept]);
        $this->assertSame('system', DB::table('audit_events')->where('action', 'document.received')->value('actor'));
    }
}
