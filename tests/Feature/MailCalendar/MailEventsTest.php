<?php

namespace Tests\Feature\MailCalendar;

use App\Domain\Gmail\GmailChangeCheck;
use App\Domain\Gmail\NeedsYouLabel;
use App\Domain\Intel\Cycle\CycleContext;
use App\Domain\Intel\Cycle\CycleRunner;
use App\Domain\Intel\Cycle\MorningReport;
use App\Domain\Intel\Cycle\Steps\RecommendAlerts;
use App\Domain\Intel\Detectors\TodoGroupsDetector;
use App\Domain\Intel\Grades;
use App\Domain\Intel\Ranker;
use App\Domain\Intel\ToDoOnly;
use App\Domain\Invoices\MailEvents;
use App\Domain\Ledger\AllocationWriter;
use App\Domain\Mail\MailboxFetcher;
use App\Domain\Mail\MailboxMessage;
use App\Domain\Telegram\Telegram;
use App\Domain\Todo\Dismissals;
use App\Domain\Todo\FindingsRegistry;
use App\Domain\Todo\TodoList;
use App\Models\Account;
use App\Models\Allocation;
use App\Models\BankTransaction;
use App\Models\Category;
use App\Models\Client;
use App\Models\Finding;
use App\Models\ImportBatch;
use App\Models\Invoice;
use App\Models\InvoiceEmail;
use App\Models\MailEvent;
use App\Models\Setting;
use App\Models\User;
use App\Support\UkTaxYear;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Tests\Feature\Invoices\FakeGmail;
use Tests\TestCase;

/**
 * Stage M, M9: a client's reply in an unpaid invoice's conversation and a remittance email become to-do items (never a
 * Telegram alert, the only new message stays "PO found"); nothing is ever marked paid from an email.
 */
class MailEventsTest extends TestCase
{
    use RefreshDatabase;

    private FakeGmail $gmail;

    private Client $acme;

    private Invoice $invoice;

    /** @var list<array> what was sent to Telegram */
    private array $telegram = [];

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake(['api.telegram.org/*' => function (Request $r) {
            $this->telegram[] = $r->data();

            return Http::response(['ok' => true, 'result' => ['message_id' => count($this->telegram)]]);
        }]);
        Sleep::fake();
        Queue::fake();
        $this->travelTo(CarbonImmutable::parse('2027-03-12 10:05', 'Europe/London'));
        $this->gmail = FakeGmail::install();
        Setting::put('po_found_seeded', true);
        Setting::put('telegram_bot_token', '123:abc');
        Setting::put('telegram_chat_id', '42');
        $this->acme = Client::query()->create(['name' => 'Acme Events', 'billing_email' => 'Acme Accounts <accounts@acme-events.example.test>']);
        $this->invoice = $this->issued('INV-0042', 138000, 'tINV');
    }

    private function issued(string $number, int $total, ?string $thread = null, string $route = 'gmail'): Invoice
    {
        $invoice = Invoice::query()->create(['status' => 'issued', 'number' => $number, 'client_id' => $this->acme->id, 'currency' => 'GBP', 'total_minor' => $total,
            'bill_to_name' => 'Acme Events', 'bill_to_email' => 'accounts@acme-events.example.test', 'issue_date' => '2027-02-20', 'due_date' => '2027-03-22',
            'sent_at' => now()->subDays(20), 'message_id' => strtolower($number).'@alexsmith.example.test']);
        InvoiceEmail::query()->create(['invoice_id' => $invoice->id, 'kind' => 'invoice', 'route' => $route, 'status' => 'sent', 'gmail_thread_id' => $thread,
            'rfc_message_id' => 'sent-'.strtolower($number).'@mail.example.test', 'sent_at' => now()->subDays(20)]);

        return $invoice;
    }

    private function paid(Invoice $invoice, int $pence): void
    {
        $account = Account::query()->firstOrCreate(['name' => 'Starling'], ['kind' => 'bank', 'provider' => 'starling']);
        $batch = ImportBatch::query()->firstOrCreate(['account_id' => $account->id, 'original_filename' => 'mar.csv'],
            ['file_sha256' => str_repeat('a', 64), 'stored_path' => 'x', 'status' => 'committed']);
        $tx = BankTransaction::query()->create(['account_id' => $account->id, 'import_batch_id' => $batch->id, 'posted_on' => '2027-03-05',
            'tax_year' => UkTaxYear::fromDate('2027-03-05')->label(), 'description' => 'Acme Events Ltd', 'counterparty' => 'Acme Events Ltd',
            'merchant_key' => 'ACME EVENTS LTD', 'amount_pence' => $pence, 'raw' => [], 'fingerprint' => 'paid-'.(++$this->n)]);
        $this->assertTrue(app(AllocationWriter::class)->decide($tx, [['kind' => 'business_income', 'category_id' => (int) Category::query()->where('code', 'turnover')->value('id'),
            'invoice_id' => $invoice->id, 'amount_pence' => $pence]]));
    }

    private function check(): void
    {
        app(GmailChangeCheck::class)->run('hourly');
    }

    /** @return array<string, array> the to-do list's items by key */
    private function items(): array
    {
        return collect(TodoList::build(100)['items'])->keyBy('key')->all();
    }

    private function item(string $prefix): ?array
    {
        return collect($this->items())->first(fn ($i, $key) => str_starts_with($key, $prefix));
    }

    // 44
    public function test_a_reply_in_an_unpaid_invoices_conversation_is_a_to_do_item(): void
    {
        $this->gmail->arrive('Acme Accounts <accounts@acme-events.example.test>', 'Re: Invoice INV-0042 from Alex Smith', ['thread' => 'tINV',
            'text' => 'Hi Alex, could you add the PO number to this one?', 'at' => now()->subHour()->timestamp]);
        $this->check();

        $event = MailEvent::query()->sole();
        $this->assertSame(['reply', $this->invoice->id, $this->acme->id, 'tINV', 'Acme Accounts'], [$event->kind, $event->invoice_id, $event->client_id, $event->thread_id, $event->sender_name]);
        $item = $this->items()[$event->todoKey()];
        $this->assertSame(['income', 1, 'Acme Events replied about INV-0042', '/invoices/'.$this->invoice->id], [$item['group'], $item['priority'], $item['title'], $item['href']]);
        $this->assertSame('12 Mar: “Re: Invoice INV-0042 from Alex Smith”. Read it in Gmail and reply yourself; Expend hasn’t changed the invoice.', $item['detail']);
        $this->assertSame([['code' => 'link', 'id' => '', 'label' => 'Open in Gmail', 'style' => 'ghost', 'href' => 'https://mail.google.com/mail/u/'.FakeGmail::ACCOUNT.'/#all/tINV']], $item['actions']);
        $this->assertSame('invoice.reply', $item['code']);

        // A newer reply replaces it; the same email again is one event.
        $this->gmail->arrive('Acme Accounts <accounts@acme-events.example.test>', 'Re: Invoice INV-0042 from Alex Smith', ['thread' => 'tINV', 'text' => 'Here it is: PO 4471.']);
        $this->travel(1)->hours();
        $this->check();
        $this->assertSame(['newer_reply', null], MailEvent::query()->orderBy('id')->pluck('resolved_why')->all());
        $this->assertCount(1, array_filter(array_keys($this->items()), fn ($k) => str_starts_with($k, 'inv_reply:')));

        // A reply in a paid invoice's conversation: nothing.
        $paid = $this->issued('INV-0043', 50000, 'tPAID');
        $this->paid($paid, 50000);
        $this->gmail->arrive('Acme Accounts <accounts@acme-events.example.test>', 'Re: Invoice INV-0043', ['thread' => 'tPAID', 'text' => 'Thanks, paid.']);
        $this->travel(1)->hours();
        $this->check();
        $this->assertSame(0, MailEvent::query()->where('invoice_id', $paid->id)->count());

        // Paid since: the open reply is closed by the check.
        $this->paid($this->invoice, 138000);
        $this->travel(1)->hours();
        $this->check();
        $this->assertSame(0, MailEvent::query()->whereNull('resolved_at')->count());
        $this->assertSame('paid', MailEvent::query()->latest('id')->first()->resolved_why);
        $this->assertNull($this->item('inv_reply:'));
    }

    // Fourth round (deploy check): the first check looks back 14 days. A reply you answered from Gmail before Expend
    // saw it is noted as answered, with no item and no label; one you haven't answered (or answered only before it came,
    // or only in a draft) is an item as before.
    public function test_a_reply_you_had_already_answered_in_gmail_is_no_item(): void
    {
        $this->gmail->arrive('Sam Producer <sam@acme-events.example.test>', 'Re: Invoice INV-0042 from Alex Smith', ['thread' => 'tINV',
            'at' => now()->subDays(8)->timestamp, 'text' => "Hi Alex,\n\nSorry for the delay on INV-0042: our finance team will pay it this Friday.\n\nSam"]);
        $this->gmail->arrive('Alex Smith <'.FakeGmail::ACCOUNT.'>', 'Re: Invoice INV-0042 from Alex Smith', ['thread' => 'tINV', 'labels' => ['SENT'],
            'at' => now()->subDays(8)->addHour()->timestamp, 'text' => 'Thanks Sam, much appreciated.']);
        $other = $this->issued('INV-0043', 50000, 'tOTHER');
        $this->gmail->arrive('Alex Smith <'.FakeGmail::ACCOUNT.'>', 'Re: Invoice INV-0043', ['thread' => 'tOTHER', 'labels' => ['SENT'],
            'at' => now()->subDays(3)->timestamp, 'text' => 'Any news on this one?']);
        $this->gmail->arrive('Sam Producer <sam@acme-events.example.test>', 'Re: Invoice INV-0043', ['thread' => 'tOTHER',
            'at' => now()->subDays(2)->timestamp, 'text' => 'Hi Alex, can you resend it with the PO on?']);
        $this->gmail->arrive('Alex Smith <'.FakeGmail::ACCOUNT.'>', 'Re: Invoice INV-0043', ['thread' => 'tOTHER', 'labels' => ['DRAFT'],
            'at' => now()->subDay()->timestamp, 'text' => 'Will do']);

        $this->check();

        $events = MailEvent::query()->orderBy('invoice_id')->get();
        $this->assertSame([[$this->invoice->id, 'answered'], [$other->id, null]], $events->map(fn (MailEvent $e) => [$e->invoice_id, $e->resolved_why])->all());
        $this->assertSame([$events[1]->todoKey()], array_values(array_filter(array_keys($this->items()), fn ($k) => str_starts_with($k, 'inv_reply:'))));
        $this->assertNotContains($events[0]->todoKey(), array_merge([], ...array_values(NeedsYouLabel::wanted())));

        // When Gmail can't show the conversation, the reply is an item (nothing is lost).
        $third = $this->issued('INV-0044', 70000, 'tTHIRD');
        $this->gmail->arrive('Sam Producer <sam@acme-events.example.test>', 'Re: Invoice INV-0044', ['thread' => 'tTHIRD', 'text' => 'Hi Alex, a question on this one.',
            'at' => now()->subMinutes(30)->timestamp]);
        $this->gmail->arrive('Alex Smith <'.FakeGmail::ACCOUNT.'>', 'Re: Invoice INV-0044', ['thread' => 'tTHIRD', 'labels' => ['SENT'], 'text' => 'Looking now.']);
        $this->gmail->failNext(500, 'threads/', 9);
        $this->travel(1)->hours();
        $this->check();
        $this->assertNull(MailEvent::query()->where('invoice_id', $third->id)->sole()->resolved_why);
        $this->assertNotEmpty($this->gmail->callsTo('threads/tTHIRD'));
    }

    // 45
    public function test_a_remittance_with_its_amount_and_invoice_says_look_for_the_payment_and_changes_nothing(): void
    {
        $before = [Allocation::query()->count(), BankTransaction::query()->count(), json_encode($this->invoice->fresh()->only(['status', 'updated_at', 'sent_at', 'closed_minor']))];
        $this->gmail->arrive('Acme Accounts <accounts@acme-events.example.test>', 'Remittance advice', [
            'text' => "Dear Alex,\n\nPlease find our remittance below.\n\nINV-0042    £1,380.00\nPaid by BACS on 11 March.", 'at' => now()->subHour()->timestamp]);
        $this->check();

        $event = MailEvent::query()->sole();
        $this->assertSame(['remittance', $this->invoice->id, 138000, 'GBP'], [$event->kind, $event->invoice_id, $event->amount_minor, $event->currency]);
        $item = $this->items()[$event->todoKey()];
        $this->assertSame(['income', 'Remittance from Acme Events for £1,380: look for the payment', '/invoices/'.$this->invoice->id.'#payments'], [$item['group'], $item['title'], $item['href']]);
        $this->assertSame('12 Mar, for INV-0042. When the money shows in your bank, link it to the invoice. Nothing is marked paid from an email.', $item['detail']);
        $this->assertSame(['Link a payment', '/invoices/'.$this->invoice->id.'#payments'], [$item['actions'][0]['label'], $item['actions'][0]['href']]);
        $this->assertSame([138000, 'GBP', 'invoice.remittance', 'owed_to_you'], [$item['amount'], $item['currency'], $item['code'], $item['direction']]);

        $this->assertSame($before, [Allocation::query()->count(), BankTransaction::query()->count(), json_encode($this->invoice->fresh()->only(['status', 'updated_at', 'sent_at', 'closed_minor']))]);
    }

    // Sixth round: a remittance that names a paid invoice isn't put on another invoice of the same amount, and one in a
    // paid invoice's own conversation isn't an item with no invoice: there's nothing to look for, so no item and no label.
    public function test_a_remittance_for_a_paid_invoice_is_no_item_and_no_label(): void
    {
        $other = $this->issued('INV-0043', 138000, 'tOTHER');
        $this->paid($this->invoice, 138000);
        $named = $this->gmail->arrive('Acme Accounts <accounts@acme-events.example.test>', 'Remittance advice',
            ['text' => 'Payment of £1,380.00 has been made for invoice INV-0042.'])['id'];
        $inThread = $this->gmail->arrive('Acme Accounts <accounts@acme-events.example.test>', 'Re: Your invoice',
            ['thread' => 'tINV', 'text' => 'Remittance: £1,380.00 paid today.'])['id'];

        $this->check();
        $this->travel(2)->hours();
        $this->check();

        $this->assertSame(0, MailEvent::query()->count(), 'Both are about INV-0042, which is paid; INV-0043 isn’t named');
        $this->assertNull($this->item('remit:'));
        $label = array_search(NeedsYouLabel::LABEL, $this->gmail->labels, true);
        foreach ([$named, $inThread] as $id) {
            $this->assertNotContains($label, $this->gmail->messages[$id]['labels']);
        }

        // Naming the paid one and the unpaid one: the unpaid one.
        $this->gmail->arrive('Acme Accounts <accounts@acme-events.example.test>', 'Remittance advice 2',
            ['text' => 'We have paid INV-0042 and INV-0043, £1,380.00 each.']);
        $this->travel(1)->hours();
        $this->check();
        $this->assertSame($other->id, MailEvent::query()->sole()->invoice_id);
    }

    // Sixth round: deleting the email deals with its item; it doesn't come back under another key, and loses its label.
    public function test_deleting_the_email_closes_its_remittance_and_a_not_relevant_stays_hidden(): void
    {
        $this->actingAs(User::factory()->create(['name' => 'Alex Smith']));
        $this->gmail->arrive('Acme Accounts <accounts@acme-events.example.test>', 'Remittance advice', ['text' => 'We have paid INV-0042, £1,380.00, by BACS today.']);
        $this->gmail->arrive('Acme Accounts <accounts@acme-events.example.test>', 'Payment advice', ['text' => 'Paid £1,380.00 and £230.00 by BACS.']);
        $this->check();
        [$dismissed, $open] = MailEvent::query()->orderBy('id')->get()->all();
        Dismissals::dismiss($dismissed->todoKey(), null, 'Already sorted');
        $this->assertNotNull($this->item('remit:'.$open->document_id));

        foreach ([$dismissed, $open] as $event) {
            $this->delete('/documents/'.$event->document_id)->assertRedirect('/documents');
        }
        TodoList::forget();

        $this->assertSame([null, null], MailEvent::query()->orderBy('id')->pluck('document_id')->all());
        $this->assertSame(['deleted', 'deleted'], MailEvent::query()->orderBy('id')->pluck('resolved_why')->all());
        $this->assertNull($this->item('remit:'));
        $this->assertSame([], NeedsYouLabel::wanted());
    }

    // 45 (no number: the client's only unpaid invoice of that amount)
    public function test_a_remittance_without_a_number_finds_the_clients_only_invoice_of_that_amount(): void
    {
        $this->issued('INV-0044', 90000);
        $this->gmail->arrive('Acme Accounts <accounts@acme-events.example.test>', 'Payment advice', ['text' => 'We have paid you £1380 today.']);
        $this->check();

        $this->assertSame($this->invoice->id, MailEvent::query()->sole()->invoice_id);
    }

    // 46
    public function test_no_amount_or_two_amounts_give_words_without_one_and_a_stranger_is_nothing(): void
    {
        $this->issued('INV-0045', 138000); // two invoices of £1,380: the amount alone can't say which
        $this->gmail->arrive('Acme Accounts <accounts@acme-events.example.test>', 'Remittance advice', ['text' => 'We have paid your invoice.']);
        $this->gmail->arrive('Acme Accounts <accounts@acme-events.example.test>', 'Payment advice 2', ['text' => 'Paid £1,380.00 and £230.00 by BACS.']);
        $this->gmail->arrive('Billing Team <billing@elsewhere.example.test>', 'Remittance advice', ['text' => 'We have paid £1,380.00 for INV-0042.']);
        $this->check();

        $events = MailEvent::query()->orderBy('id')->get();
        $this->assertCount(2, $events, 'A sender who isn’t a client, outside an invoice’s conversation: nothing');
        foreach ($events as $event) {
            $this->assertSame([null, null, $this->acme->id], [$event->amount_minor, $event->invoice_id, $event->client_id]);
            $item = $this->items()[$event->todoKey()];
            $this->assertSame('Remittance from Acme Events: look for the payment', $item['title']);
            // Worded for its button: which invoice is found from the client's page.
            $this->assertSame('12 Mar. When the money shows in your bank, link it to the right invoice from the client’s page. Nothing is marked paid from an email.', $item['detail']);
            $this->assertSame(['/clients/'.$this->acme->id, 'Open the client'], [$item['href'], $item['actions'][0]['label']]);
            $this->assertArrayNotHasKey('amount', $item);
        }
        $this->assertNull(MailEvents::amountIn('Paid £1,380.00 and £230.00'));
        $this->assertSame(138000, MailEvents::amountIn('GBP 1,380.00 (£1,380.00, £1380)'));
    }

    // 47
    public function test_the_mailbox_route_finds_a_reply_by_its_in_reply_to(): void
    {
        $invoice = $this->issued('INV-0046', 65000, null, 'mailer');
        Setting::put('allowed_senders', ['alex@example.test']);
        $raw = "Return-Path: <alex+caf_=ledger=expend.example.test@example.test>\r\n"
            ."Authentication-Results: mx.expend.example.test; spf=pass smtp.mailfrom=example.test\r\n"
            ."From: Acme Accounts <accounts@acme-events.example.test>\r\nTo: Alex Smith <alex@example.test>\r\nSubject: Re: Invoice INV-0046\r\n"
            ."Message-ID: <reply-46@acme-events.example.test>\r\nIn-Reply-To: <sent-inv-0046@mail.example.test>\r\n"
            ."References:\r\n <sent-inv-0046@mail.example.test>\r\nContent-Type: text/plain; charset=utf-8\r\n\r\nHi Alex, which bank details should we use?\r\n";
        $result = app(MailboxFetcher::class)->takeIn([new MailboxMessage(fn () => $raw, 'accounts@acme-events.example.test', 'Re: Invoice INV-0046', 'reply-46@acme-events.example.test', fn () => null)]);
        $this->assertSame(1, $result['taken']);

        $event = MailEvent::query()->sole();
        $this->assertSame(['reply', $invoice->id, null], [$event->kind, $event->invoice_id, $event->thread_id]);
        $item = $this->items()[$event->todoKey()];
        $this->assertSame('Acme Events replied about INV-0046', $item['title']);
        $this->assertSame(['Open the email', '/documents/'.$event->document_id], [$item['actions'][0]['label'], $item['actions'][0]['href']]);
        // Worded for its button: no Gmail conversation to read it in.
        $this->assertStringEndsWith('. Read it and reply from your own email; Expend hasn’t changed the invoice.', $item['detail']);
        $this->assertStringNotContainsString('Gmail', $item['detail']);

        // Held mail (from someone not allowed to send to the mailbox) is never an event.
        $held = str_replace(['Return-Path: <alex+caf_=ledger=expend.example.test@example.test>', 'reply-46@', 'which bank details'], ['Return-Path: <accounts@acme-events.example.test>', 'reply-47@', 'which account'], $raw);
        app(MailboxFetcher::class)->takeIn([new MailboxMessage(fn () => $held, 'accounts@acme-events.example.test', 'Re: Invoice INV-0046', 'reply-47@acme-events.example.test', fn () => null)]);
        $this->assertSame(1, MailEvent::query()->count());
    }

    // 48
    public function test_the_keys_classify_with_grades_and_the_weekly_message_has_no_address(): void
    {
        $this->gmail->arrive('Acme Accounts <accounts@acme-events.example.test>', 'Re: Invoice INV-0042 (accounts@acme-events.example.test)', ['thread' => 'tINV', 'text' => 'Query on this one.']);
        $this->gmail->arrive('Acme Accounts <accounts@acme-events.example.test>', 'Remittance advice', ['text' => 'INV-0042 £1,380.00 paid.']);
        $this->check();
        [$reply, $remit] = MailEvent::query()->orderBy('id')->get()->partition(fn ($e) => $e->kind === 'reply')->map->first()->values()->all();

        $this->assertSame(['invoice.reply', 'inv:'.$this->invoice->id, 'none'], array_values(array_intersect_key(TodoGroupsDetector::classify($reply->todoKey()), array_flip(['code', 'subject_ref', 'direction']))));
        $this->assertSame(['invoice.remittance', 'inv:'.$this->invoice->id, 'owed_to_you'], array_values(array_intersect_key(TodoGroupsDetector::classify($remit->todoKey()), array_flip(['code', 'subject_ref', 'direction']))));
        $this->assertSame(Grades::CERTAIN, Grades::forCode('invoice.reply')[0]);
        $this->assertSame(Grades::POSSIBLE, Grades::forCode('invoice.remittance')[0]);
        $this->assertStringContainsString('[email]', $this->items()[$reply->todoKey()]['detail'], 'An address in the subject isn’t shown');

        Telegram::sendTodo('42');
        $text = implode("\n", array_map(fn ($m) => (string) ($m['text'] ?? ''), $this->telegram));
        $this->assertStringContainsString('Acme Events replied about INV-0042', $text);
        $this->assertStringContainsString('Remittance from Acme Events for £1,380', $text);
        $this->assertStringNotContainsString('@', $text);
    }

    // 48a
    public function test_a_remittance_and_a_reply_are_never_alerted_but_are_in_the_report_and_the_digest(): void
    {
        Setting::put('intel_cycle', 'on');
        Setting::put('job_finder_auto', false);
        Setting::put('telegram_buttons_on', true);
        $this->actingAs(User::factory()->create(['name' => 'Alex Smith']));
        $this->gmail->arrive('Acme Accounts <accounts@acme-events.example.test>', 'Re: Invoice INV-0042', ['thread' => 'tINV', 'text' => 'Query on this one.']);
        $this->gmail->arrive('Acme Accounts <accounts@acme-events.example.test>', 'Remittance advice', ['text' => 'INV-0042 £1,380.00 paid.']);
        $this->check();
        $this->telegram = [];

        $items = collect($this->items());
        $remit = $items->first(fn ($i, $k) => str_starts_with($k, 'remit:'));
        $this->assertGreaterThan(Ranker::CRITICAL_PENCE, $remit['score'] ?? 0, 'It would be critical');
        FindingsRegistry::refresh();
        $this->assertSame(['invoice.remittance', 'invoice.reply'], Finding::query()->whereIn('code', ToDoOnly::NOT_ALERTED)->where('state', 'open')->orderBy('code')->pluck('code')->all());

        // Alerts: none for them.
        (new RecommendAlerts)->run(new CycleContext(runId: 1, deadline: now()->addMinute()));
        $this->assertSame([], array_values(array_filter($this->telegram, fn ($m) => str_contains((string) ($m['text'] ?? ''), 'Acme Events'))));

        // The morning report's message and the Monday list carry them, with no address.
        $report = MorningReport::build(app(CycleRunner::class)->start('morning'));
        $text = MorningReport::telegram($report);
        $this->assertStringContainsString('• Remittance from Acme Events for £1,380: look for the payment', $text);
        $this->assertStringContainsString('• Acme Events replied about INV-0042', $text);
        $this->telegram = [];
        Telegram::sendTodo('42');
        $digest = implode("\n", array_map(fn ($m) => (string) ($m['text'] ?? ''), $this->telegram));
        $this->assertStringContainsString('Remittance from Acme Events for £1,380', $digest);
        $this->assertStringContainsString('Acme Events replied about INV-0042', $digest);
        $this->assertStringNotContainsString('@', $text.$digest);
    }
}
