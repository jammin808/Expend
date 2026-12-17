<?php

namespace Tests\Feature\MailCalendar;

use App\Domain\Documents\DocumentIntake;
use App\Domain\Gmail\GmailChangeCheck;
use App\Domain\Gmail\GmailClient;
use App\Domain\Gmail\GmailScanner;
use App\Domain\Mail\MailboxFetcher;
use App\Domain\Mail\MailboxMessage;
use App\Domain\Todo\TodoList;
use App\Models\Client;
use App\Models\Document;
use App\Models\DocumentArrival;
use App\Models\Invoice;
use App\Models\MailCheck;
use App\Models\MailEvent;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use RuntimeException;
use Tests\Feature\Invoices\FakeGmail;
use Tests\TestCase;

/**
 * Stage M, M5: what Expend read, and why. Each time a document arrives (Gmail or the forwarding mailbox) one row says
 * by which route, why it was kept and by which check; the same message found twice is one row. Skipped mail isn't
 * stored, so it's never listed. Settings › Integrations shows the newest 30, by sender name and subject, never an
 * address.
 */
class ReadLogTest extends TestCase
{
    use RefreshDatabase;

    private FakeGmail $gmail;

    /** @var list<string> the mailbox messages marked as read, by Message-ID */
    private array $seen = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Sleep::fake();
        Queue::fake();
        $this->gmail = FakeGmail::install();
        Setting::put('po_found_seeded', true);
        Client::query()->create(['name' => 'Acme Events', 'billing_email' => 'Acme Accounts <accounts@acme-events.example.test>']);
    }

    /** A message in the forwarding mailbox ($from as the mailbox gives it: the bare address); $broken: reading it fails. */
    private function mailbox(string $from, string $subject, string $messageId, bool $broken = false): MailboxMessage
    {
        $raw = "From: Alex Smith <{$from}>\r\nTo: Expend <ledger@expend.example.test>\r\nSubject: {$subject}\r\nMessage-ID: <{$messageId}>\r\n"
            ."Authentication-Results: mx.expend.example.test; dmarc=pass header.from=example.test\r\nContent-Type: text/plain; charset=utf-8\r\n\r\n"
            ."Forwarded for the arena job.\r\n";

        return new MailboxMessage(
            fn () => $broken ? throw new RuntimeException('Could not read this message') : $raw,
            $from, $subject, $messageId,
            function () use ($messageId) {
                $this->seen[] = $messageId;
            },
        );
    }

    // 26
    public function test_kept_gmail_mail_is_logged_once_with_its_reason_and_check(): void
    {
        $kept = $this->gmail->arrive('Acme Producer <producer@acme-events.example.test>', 'Crew for the arena', ['text' => 'Crew call is 8am.']);
        $this->gmail->arrive('Deals <news@shop.example.test>', 'This week only');

        $check = app(GmailChangeCheck::class)->run('hourly');

        $row = DocumentArrival::query()->sole();
        $email = Document::query()->whereNull('parent_id')->sole();
        $this->assertSame([$email->id, 'gmail', $kept['id'], 'client', $check->id], [$row->document_id, $row->channel, $row->external_id, $row->reason, $row->mail_check_id]);
        $this->assertSame('Acme Producer <producer@acme-events.example.test>', $row->sender);
        $this->assertSame('Crew for the arena', $row->subject);
        $this->assertNotNull($row->observed_at);

        // Found again (a job's search, or the same file handed in again): still one row.
        app(GmailScanner::class)->store($kept['id'], 'job_documents');
        app(DocumentIntake::class)->store(GmailClient::message($kept['id'])['raw'], 'Crew for the arena.eml', 'message/rfc822', 'gmail',
            ['external_id' => $kept['id'], 'reason' => 'search:job_documents']);
        $this->assertSame(1, DocumentArrival::query()->count());
        $this->assertSame(1, Document::query()->whereNull('parent_id')->count());
        $this->assertSame(1, MailCheck::query()->count());
    }

    // 27
    public function test_the_mailbox_logs_forwarded_and_held_mail_and_gives_up_on_a_broken_message_after_three_tries(): void
    {
        Setting::put('allowed_senders', ['alex@example.test']);
        $messages = fn () => [
            $this->mailbox('alex@example.test', 'Fwd: PO 4471', 'fw1@example.test'),
            $this->mailbox('broken@venue.example.test', 'Broken one', 'bad1@example.test', true),
            $this->mailbox('someone@elsewhere.example.test', 'Free tickets', 'st1@elsewhere.example.test'),
        ];

        $first = app(MailboxFetcher::class)->takeIn($messages());

        $this->assertSame(['taken' => 1, 'held' => 1, 'failed' => 1], $first);
        $this->assertSame(['fw1@example.test', 'st1@elsewhere.example.test'], $this->seen, 'The broken one isn’t marked as read: tried again next time');
        $rows = DocumentArrival::query()->orderBy('id')->get();
        $this->assertSame([['email', 'fw1@example.test', 'forwarded'], ['email', 'st1@elsewhere.example.test', 'held']],
            $rows->map(fn ($r) => [$r->channel, $r->external_id, $r->reason])->all());
        $this->assertSame(['new', 'held'], Document::query()->orderBy('id')->pluck('status')->all());
        $this->assertSame([], MailboxFetcher::givenUp());

        // The next two fetches: the kept ones are kept once; the broken one is given up on at its third failure.
        $this->seen = [];
        app(MailboxFetcher::class)->takeIn($messages());
        $this->assertNotContains('bad1@example.test', $this->seen);
        $this->seen = [];
        $third = app(MailboxFetcher::class)->takeIn($messages());

        $this->assertSame(1, $third['failed']);
        $this->assertContains('bad1@example.test', $this->seen, 'Marked as read at the third failure');
        $this->assertSame(['Broken one'], array_column(MailboxFetcher::givenUp(), 'subject'));
        $this->assertSame(2, DocumentArrival::query()->count(), 'One row each, however often seen');

        $gmail = $this->actingAs(User::factory()->create())->get('/settings/integrations')->assertOk()->viewData('page')['props']['gmail'];
        $this->assertSame(['Broken one'], array_column($gmail['mailbox_given_up'], 'subject'));
        $this->assertSame([['forwarded', 'example.test', 'Forwarded to your Expend mailbox'], ['forwarded', 'elsewhere.example.test', 'Forwarded, held for you to approve']],
            collect($gmail['reads'])->sortBy('id')->map(fn ($r) => [$r['route'], $r['sender_name'], $r['reason_words']])->values()->all());
    }

    // 27 (remittance part): a remittance you forwarded to the mailbox counts by its original sender, a client.
    public function test_a_remittance_forwarded_to_the_mailbox_is_a_to_do_item_from_its_original_sender(): void
    {
        Setting::put('allowed_senders', ['alex@example.test']);
        $acme = Client::query()->where('name', 'Acme Events')->sole();
        $invoice = Invoice::query()->create(['status' => 'issued', 'number' => 'INV-0042', 'client_id' => $acme->id, 'currency' => 'GBP', 'total_minor' => 138000,
            'bill_to_name' => 'Acme Events', 'issue_date' => now()->subDays(20)->toDateString(), 'due_date' => now()->addDays(10)->toDateString(), 'sent_at' => now()->subDays(20)]);
        $raw = "From: Alex Smith <alex@example.test>\r\nTo: Expend <ledger@expend.example.test>\r\nSubject: Fwd: Remittance advice\r\nMessage-ID: <fw-remit@example.test>\r\n"
            ."Authentication-Results: mx.expend.example.test; dmarc=pass header.from=example.test\r\nContent-Type: text/plain; charset=utf-8\r\n\r\n"
            ."---------- Forwarded message ---------\r\nFrom: Acme Events <accounts@acme-events.example.test>\r\nDate: Tue, 9 Mar 2027 at 10:12\r\n"
            ."Subject: Remittance advice\r\nTo: Alex Smith <alex@example.test>\r\n\r\nWe have paid INV-0042, £1,380.00, by BACS today.\r\n";

        $result = app(MailboxFetcher::class)->takeIn([new MailboxMessage(fn () => $raw, 'alex@example.test', 'Fwd: Remittance advice', 'fw-remit@example.test', fn () => null)]);

        $this->assertSame(1, $result['taken']);
        $event = MailEvent::query()->sole();
        $this->assertSame(['remittance', $invoice->id, $acme->id, 138000, 'Acme Events'], [$event->kind, $event->invoice_id, $event->client_id, $event->amount_minor, $event->sender_name]);
        $item = collect(TodoList::build(100)['items'])->firstWhere('key', $event->todoKey());
        $this->assertSame('Remittance from Acme Events for £1,380: look for the payment', $item['title']);
        $this->assertSame('/invoices/'.$invoice->id.'#payments', $item['href']);
    }

    // 28
    public function test_settings_shows_the_check_and_the_read_log_in_words_without_skipped_mail_or_addresses(): void
    {
        $this->gmail->arrive('Acme Producer <producer@acme-events.example.test>', 'Crew for the arena', ['text' => 'Crew call is 8am.']);
        $this->gmail->arrive('Venue Team <team@venue.example.test>', 'Purchase order for March');
        $this->gmail->arrive('Deals <news@shop.example.test>', 'This week only');
        app(GmailChangeCheck::class)->run('hourly');

        $gmail = $this->actingAs(User::factory()->create())->get('/settings/integrations')->assertOk()->viewData('page')['props']['gmail'];

        $this->assertSame(['done', 3, 2, 1], [$gmail['check']['last']['status'], $gmail['check']['last']['seen'], $gmail['check']['last']['kept'], $gmail['check']['last']['skipped']]);
        $this->assertSame([0, 10, false], [$gmail['check']['reading'], $gmail['check']['per_hour'], $gmail['check']['running']]);
        $reads = collect($gmail['reads'])->sortBy('subject')->values();
        $this->assertSame([['gmail', 'Acme Producer', 'Crew for the arena', 'From a client'], ['gmail', 'Venue Team', 'Purchase order for March', 'Mentions a PO']],
            $reads->map(fn ($r) => [$r['route'], $r['sender_name'], $r['subject'], $r['reason_words']])->all());
        $this->assertNotContains('This week only', $reads->pluck('subject')->all(), 'Skipped mail isn’t stored, so isn’t listed');
        $this->assertStringNotContainsString('@', json_encode($gmail['reads']), 'Names, never addresses');
        foreach ($reads as $r) {
            $this->assertNotNull(Document::query()->find($r['document_id']));
            $this->assertNotEmpty($r['at']);
        }
    }
}
