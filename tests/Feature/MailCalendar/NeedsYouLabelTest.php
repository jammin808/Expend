<?php

namespace Tests\Feature\MailCalendar;

use App\Domain\Gmail\GmailChangeCheck;
use App\Domain\Gmail\GmailClient;
use App\Domain\Gmail\NeedsYouLabel;
use App\Domain\Ledger\AllocationWriter;
use App\Domain\Todo\Dismissals;
use App\Domain\Todo\TodoList;
use App\Events\GoogleAccountChanged;
use App\Models\Account;
use App\Models\AuditEvent;
use App\Models\BankTransaction;
use App\Models\Category;
use App\Models\Client;
use App\Models\Document;
use App\Models\DocumentArrival;
use App\Models\GmailFlag;
use App\Models\GmailMessage;
use App\Models\ImportBatch;
use App\Models\Invoice;
use App\Models\InvoiceEmail;
use App\Models\JobFind;
use App\Models\MailCheck;
use App\Models\MailEvent;
use App\Models\Setting;
use App\Models\User;
use App\Models\WorkJob;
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
 * Stage M, M8: Expend's own Gmail label "Expend/Needs you", on the emails behind open to-do items and off again when
 * they're dealt with. Only on emails Expend kept; deleting the label in Gmail switches it off; the switch in Settings
 * takes it off what Expend labelled, once.
 */
class NeedsYouLabelTest extends TestCase
{
    use RefreshDatabase;

    private FakeGmail $gmail;

    private Client $acme;

    private Invoice $invoice;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);
        Sleep::fake();
        Queue::fake();
        $this->travelTo(CarbonImmutable::parse('2027-03-12 10:05', 'Europe/London'));
        $this->gmail = FakeGmail::install();
        Setting::put('po_found_seeded', true);
        $this->acme = Client::query()->create(['name' => 'Acme Events', 'billing_email' => 'Acme Accounts <accounts@acme-events.example.test>']);
        $this->invoice = Invoice::query()->create(['status' => 'issued', 'number' => 'INV-0042', 'client_id' => $this->acme->id, 'currency' => 'GBP', 'total_minor' => 138000,
            'bill_to_name' => 'Acme Events', 'bill_to_email' => 'accounts@acme-events.example.test', 'issue_date' => '2027-02-20', 'due_date' => '2027-03-22',
            'sent_at' => now()->subDays(20), 'message_id' => 'inv-0042@alexsmith.example.test']);
        InvoiceEmail::query()->create(['invoice_id' => $this->invoice->id, 'kind' => 'invoice', 'route' => 'gmail', 'status' => 'sent', 'gmail_thread_id' => 'tINV',
            'rfc_message_id' => 'sent-inv-0042@mail.example.test', 'sent_at' => now()->subDays(20)]);
    }

    private function check(): MailCheck
    {
        app(GmailChangeCheck::class)->run('hourly');

        return MailCheck::query()->latest('id')->first();
    }

    /** A remittance from the client, in its own conversation: its Gmail id. */
    private function remittance(string $thread = 'tR', string $text = 'We have paid £1,380.00 today.'): string
    {
        return $this->gmail->arrive('Acme Accounts <accounts@acme-events.example.test>', 'Remittance advice', ['thread' => $thread, 'text' => $text])['id'];
    }

    private function labelId(): ?string
    {
        return array_search(NeedsYouLabel::LABEL, $this->gmail->labels, true) ?: null;
    }

    private function hasLabel(string $id): bool
    {
        return in_array($this->labelId(), $this->gmail->messages[$id]['labels'], true);
    }

    /** @return list<string> the label calls made: the labels list, making one, and adding or taking off */
    private function labelCalls(): array
    {
        return [...$this->gmail->callsTo('labels'), ...$this->gmail->callsTo('messages/batchModify')];
    }

    private function audits(string $action): array
    {
        return AuditEvent::query()->where('action', $action)->orderBy('id')->get()->all();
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

    // 38
    public function test_a_missing_label_is_made_in_gmails_orange_and_audited(): void
    {
        $id = $this->remittance();
        $check = $this->check();

        $event = MailEvent::query()->sole();
        $made = $this->gmail->callsTo('labels');
        $this->assertSame(['GET labels', 'POST labels'], $made);
        $labelId = $this->labelId();
        $this->assertNotNull($labelId);
        $this->assertSame($labelId, Setting::get('gmail_needs_you_label_id'));
        $this->assertTrue($this->hasLabel($id));
        $this->assertSame([[$id], [$labelId]], [$this->gmail->modified[0]['ids'], $this->gmail->modified[0]['addLabelIds']]);
        $this->assertSame([1, 0], [$check->labelled, $check->unlabelled]);

        $created = $this->audits('gmail.label_created');
        $this->assertCount(1, $created);
        $this->assertSame(['Settings', ['name' => 'Expend/Needs you'], 'system'], [$created[0]->subject_type, $created[0]->after, $created[0]->actor]);
        $added = $this->audits('gmail.needs_you_added');
        $this->assertCount(1, $added);
        $this->assertSame(['count' => 1, 'messages' => [$id], 'keys' => [$event->todoKey()]], $added[0]->after);
        $flag = GmailFlag::query()->sole();
        $this->assertSame([$id, 'tR', [$event->todoKey()], null], [$flag->message_id, $flag->thread_id, $flag->todo_keys, $flag->unlabelled_at]);

        // Nothing changed: the next check makes no label call and writes no audit.
        $this->gmail->calls = [];
        $this->travel(1)->hours();
        $check = $this->check();
        $this->assertSame([], $this->labelCalls());
        $this->assertSame([0, 0], [$check->labelled, $check->unlabelled]);
        $this->assertCount(1, $this->audits('gmail.needs_you_added'));
    }

    // 38
    public function test_a_label_already_in_gmail_is_found_by_its_name(): void
    {
        $this->gmail->labels['Label_77'] = 'Expend/Needs you';
        $id = $this->remittance();
        $this->check();

        $this->assertSame(['GET labels'], $this->gmail->callsTo('labels'), 'Found, not made');
        $this->assertSame('Label_77', Setting::get('gmail_needs_you_label_id'));
        $this->assertTrue($this->hasLabel($id));
        $this->assertSame([], $this->audits('gmail.label_created'));
    }

    // 39
    public function test_the_label_stays_while_the_item_is_open_or_snoozed_and_comes_off_when_its_dismissed(): void
    {
        $id = $this->remittance();
        $this->check();
        $event = MailEvent::query()->sole();
        $key = $event->todoKey();
        $this->assertTrue($this->hasLabel($id));

        // Snoozed: the item is still open, so the label stays.
        Dismissals::dismiss($key, 7, null);
        $this->assertSame('snoozed', Dismissals::hiddenNow($key));
        $this->travel(1)->hours();
        $check = $this->check();
        $this->assertTrue($this->hasLabel($id));
        $this->assertSame([0, 0], [$check->labelled, $check->unlabelled]);

        // Marked not relevant: off.
        Dismissals::undo($key);
        Dismissals::dismiss($key, null, 'Not relevant');
        $this->assertSame('dismissed', Dismissals::hiddenNow($key));
        $this->travel(1)->hours();
        $check = $this->check();
        $this->assertFalse($this->hasLabel($id));
        $this->assertSame([0, 1], [$check->labelled, $check->unlabelled]);
        $this->assertNotNull(GmailFlag::query()->sole()->unlabelled_at);
        $removed = $this->audits('gmail.needs_you_removed');
        $this->assertCount(1, $removed);
        $this->assertSame(['count' => 1, 'messages' => [$id], 'keys' => []], $removed[0]->after);
        $this->assertSame([[$id], [$this->labelId()]], [last($this->gmail->modified)['ids'], last($this->gmail->modified)['removeLabelIds']]);
    }

    // 39
    public function test_the_label_comes_off_when_the_invoice_is_paid(): void
    {
        $id = $this->remittance('tR', 'We have paid INV-0042 for £1,380.00.');
        $this->check();
        $this->assertSame($this->invoice->id, MailEvent::query()->sole()->invoice_id);
        $this->assertTrue($this->hasLabel($id));

        $this->paid($this->invoice, 138000);
        $this->travel(1)->hours();
        $check = $this->check();

        $this->assertSame('paid', MailEvent::query()->sole()->resolved_why);
        $this->assertFalse($this->hasLabel($id));
        $this->assertSame(1, $check->unlabelled);
    }

    // A possible PO for a job with none (the "No PO" item), until the job's PO is settled.
    public function test_a_possible_po_for_a_job_without_one_is_labelled_until_the_job_is_settled(): void
    {
        $job = WorkJob::query()->create(['title' => 'Acme Awards', 'client_id' => $this->acme->id, 'starts_on' => '2027-03-20', 'ends_on' => '2027-03-20', 'status' => 'booked']);
        $id = $this->gmail->arrive('Acme Accounts <accounts@acme-events.example.test>', 'Purchase order for the awards', ['thread' => 'tPO', 'text' => 'See attached.'])['id'];
        $this->check();
        $doc = GmailMessage::query()->where('message_id', $id)->sole()->document_id;
        JobFind::query()->create(['work_job_id' => $job->id, 'type' => 'document', 'ref' => (string) $doc, 'status' => 'possible', 'label' => 'x', 'detail' => 'x']);

        $this->travel(1)->hours();
        $this->check();
        $this->assertTrue($this->hasLabel($id));
        $this->assertSame(['no_po:'.$job->id], GmailFlag::query()->where('message_id', $id)->sole()->todo_keys);

        $job->update(['po_not_required' => true]);
        $this->travel(1)->hours();
        $this->check();
        $this->assertFalse($this->hasLabel($id));
    }

    /** The Gmail id and kept document of an email from Acme Events, kept by a check. */
    private function kept(string $subject, string $thread, int $daysAgo = 0): array
    {
        $id = $this->gmail->arrive('Acme Accounts <accounts@acme-events.example.test>', $subject, ['thread' => $thread, 'text' => $subject.'.', 'at' => now()->subDays($daysAgo)->timestamp])['id'];

        return [$id, $thread];
    }

    private function docOf(string $id): int
    {
        return (int) GmailMessage::query()->where('message_id', $id)->sole()->document_id;
    }

    private function propose(WorkJob $job, string $id): void
    {
        JobFind::query()->create(['work_job_id' => $job->id, 'type' => 'document', 'ref' => (string) $this->docOf($id), 'status' => 'possible', 'label' => 'x',
            'detail' => 'It mentions Acme Events, but not the job’s dates or PO']);
    }

    // Fourth round (after the deploy check): only an email that may be a PO, for a job that still wants one, gets the
    // label: not a newsletter the job search proposed, not another job's PO, not for a job invoiced or finished more
    // than 120 days ago, and not a reply in the PO's conversation.
    public function test_only_a_likely_po_for_a_job_that_still_wants_one_is_labelled(): void
    {
        $awards = WorkJob::query()->create(['title' => 'Acme Awards', 'client_id' => $this->acme->id, 'starts_on' => '2027-03-20', 'ends_on' => '2027-03-20', 'status' => 'booked']);
        $summer = WorkJob::query()->create(['title' => 'Acme Summer Party', 'client_id' => $this->acme->id, 'starts_on' => '2026-07-08', 'ends_on' => '2026-07-08', 'status' => 'done']);
        $launch = WorkJob::query()->create(['title' => 'Acme Launch', 'client_id' => $this->acme->id, 'starts_on' => '2027-02-10', 'ends_on' => '2027-02-10', 'status' => 'done']);
        Invoice::query()->create(['status' => 'issued', 'number' => 'INV-0043', 'client_id' => $this->acme->id, 'work_job_id' => $launch->id, 'currency' => 'GBP',
            'total_minor' => 50000, 'bill_to_name' => 'Acme Events', 'issue_date' => '2027-02-11', 'due_date' => '2027-03-13']);
        $conference = WorkJob::query()->create(['title' => 'Acme Conference', 'client_id' => $this->acme->id, 'starts_on' => '2027-02-24', 'ends_on' => '2027-02-24',
            'status' => 'done', 'po_number' => 'PO 4471']);

        [$po] = $this->kept('Purchase order for the awards', 'tPO', 3);
        [$news] = $this->kept('Acme Events crew call update March', 'tNews', 9);
        [$other] = $this->kept('PO 4471 for Acme Conference', 'tConf', 10);
        [$old] = $this->kept('PO for the summer party', 'tSummer', 2);
        [$billed] = $this->kept('Purchase order for the launch', 'tLaunch', 2);
        $this->check();
        $reply = $this->kept('Re: Purchase order for the awards', 'tPO', 1)[0];
        $this->travel(1)->hours();
        $this->check();
        $this->assertNotNull(GmailMessage::query()->where('message_id', $reply)->first(), 'The reply is kept');

        Document::query()->whereKey($this->docOf($other))->update(['work_job_id' => $conference->id, 'job_linked_by' => 'rules']);
        foreach ([$po, $news, $other] as $id) {
            $this->propose($awards, $id);
        }
        $this->propose($summer, $old);
        $this->propose($launch, $billed);

        $this->assertSame([$po => ['no_po:'.$awards->id]], NeedsYouLabel::wanted());
        app(NeedsYouLabel::class)->sync();
        $this->assertTrue($this->hasLabel($po));
        foreach ([$news, $other, $old, $billed, $reply] as $id) {
            $this->assertFalse($this->hasLabel($id), GmailMessage::query()->where('message_id', $id)->value('subject'));
        }
    }

    // Fourth round: the label goes on the email behind the item and the ones after it in the conversation, never on
    // the older ones kept before it (a booking conversation can go back years).
    public function test_older_emails_in_a_tracked_conversation_are_not_labelled(): void
    {
        [$older] = $this->kept('Booking for the awards', 'tR', 10);
        $this->check();
        $this->assertNotNull(GmailMessage::query()->where('message_id', $older)->first(), 'The older email is kept');
        $this->travel(1)->hours();
        $first = $this->remittance();
        $this->check();
        $this->travel(1)->hours();
        $next = $this->gmail->arrive('Acme Accounts <accounts@acme-events.example.test>', 'Re: Remittance advice', ['thread' => 'tR', 'text' => 'Any news?'])['id'];
        $this->check();

        $this->assertTrue($this->hasLabel($first));
        $this->assertTrue($this->hasLabel($next));
        $this->assertFalse($this->hasLabel($older));
    }

    // 40
    public function test_a_new_message_in_a_tracked_conversation_is_kept_and_labelled(): void
    {
        $first = $this->remittance();
        $this->check();
        $key = MailEvent::query()->sole()->todoKey();

        // Someone who isn't a client writes in the same conversation: kept because the conversation needs you.
        $this->travel(1)->hours();
        $next = $this->gmail->arrive('Pat Jones <pat@bank.example.test>', 'Re: Remittance advice', ['thread' => 'tR', 'text' => 'Following up on the payment above.'])['id'];
        $check = $this->check();

        $kept = GmailMessage::query()->where('message_id', $next)->sole();
        $this->assertSame('needs_you', DocumentArrival::query()->where('document_id', $kept->document_id)->value('reason'));
        $this->assertTrue($this->hasLabel($next));
        $this->assertTrue($this->hasLabel($first));
        $this->assertSame([1, 0], [$check->labelled, $check->unlabelled]);
        $this->assertSame([$key], GmailFlag::query()->where('message_id', $next)->sole()->todo_keys);
    }

    // 41
    public function test_never_on_an_email_expend_didnt_keep(): void
    {
        // A newsletter in the same conversation, skipped (never stored), and a stray event whose email was never kept.
        $skipped = $this->gmail->arrive('Deals <news@shop.example.test>', 'This week only', ['thread' => 'tR', 'at' => now()->subMinutes(10)->timestamp])['id'];
        $id = $this->remittance();
        $stray = $this->gmail->receive('Acme Accounts <accounts@acme-events.example.test>', 'Old remittance', 'tOld', [], now()->subDays(30)->timestamp)['id'];
        $this->check();
        $this->assertSame(0, GmailMessage::query()->where('message_id', $skipped)->count());
        MailEvent::query()->create(['kind' => 'remittance', 'gmail_message_id' => $stray, 'thread_id' => 'tOld', 'client_id' => $this->acme->id, 'received_at' => now()]);
        $this->assertNull(GmailMessage::query()->where('message_id', $stray)->first());

        $this->travel(1)->hours();
        $this->check();

        $this->assertTrue($this->hasLabel($id));
        $this->assertFalse($this->hasLabel($skipped));
        $this->assertFalse($this->hasLabel($stray));
        $this->assertSame([$id], array_values(array_unique(array_merge(...array_map(fn ($b) => $b['ids'], $this->gmail->modified)))));
        $this->assertSame([], array_keys(NeedsYouLabel::wanted(), $stray));
    }

    // 42
    public function test_deleting_the_label_in_gmail_switches_it_off_and_it_isnt_made_again(): void
    {
        $id = $this->remittance();
        $this->check();
        $labelId = $this->labelId();
        $this->assertTrue($this->hasLabel($id));

        // You delete the label in Gmail between Expend listing the labels and adding it: Gmail answers "Invalid label".
        $this->gmail->before = function (Request $r) use ($labelId) {
            if (str_ends_with(parse_url($r->url(), PHP_URL_PATH), 'messages/batchModify')) {
                unset($this->gmail->labels[$labelId]);
            }
        };
        $this->travel(1)->hours();
        $second = $this->remittance('tR2', 'We have paid £230.00.');
        $this->check();
        $this->gmail->before = null;

        $this->assertFalse(Setting::get('gmail_label_needs_you'));
        $this->assertNull(Setting::get('gmail_needs_you_label_id'));
        $this->assertSame(0, GmailFlag::query()->whereNull('unlabelled_at')->count(), 'Every row cleared');
        $status = Setting::get('gmail_needs_you_status');
        $this->assertSame([true, 'You deleted the label in Gmail'], [$status['deleted_by_you'], $status['message']]);
        $off = $this->audits('gmail.needs_you_off');
        $this->assertCount(1, $off);
        $this->assertSame(['You deleted the label in Gmail', 'system', 'Settings'], [$off[0]->reason, $off[0]->actor, $off[0]->subject_type]);
        $this->assertFalse($this->hasLabel($second));

        // Settings says so and the switch shows off.
        $this->actingAs(User::factory()->create());
        $this->get('/settings/integrations')->assertInertia(fn ($page) => $page
            ->where('gmail.needs_you.on', false)->where('gmail.needs_you.status.deleted_by_you', true)
            ->where('gmail.needs_you.label', 'Expend/Needs you')->where('gmail.needs_you.count', 0));

        // Later checks don't make it again.
        $this->gmail->calls = [];
        $this->travel(1)->hours();
        $this->remittance('tR3', 'We have paid £90.00.');
        $this->check();
        $this->assertSame([], $this->labelCalls());
        $this->assertNotContains(NeedsYouLabel::LABEL, $this->gmail->labels);

        // Turned back on in Settings: the "you deleted it" line goes and the next check makes it again.
        $this->put('/settings/integrations/gmail', ['label_invoiced' => false, 'label_needs_you' => true])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertTrue(Setting::get('gmail_label_needs_you'));
        $this->assertNull(Setting::get('gmail_needs_you_status'));
        $this->assertTrue(AuditEvent::query()->where('action', 'settings.gmail')->latest('id')->first()->after['label_needs_you']);
        $this->travel(1)->hours();
        $this->check();
        $this->assertNotNull($this->labelId());
        $this->assertTrue($this->hasLabel($second));
    }

    // 42: the stored label is no longer in Gmail's list
    public function test_a_label_gone_from_gmails_list_is_also_taken_as_you_deleting_it(): void
    {
        $this->remittance();
        $this->check();
        unset($this->gmail->labels[$this->labelId()]);
        $changes = count($this->gmail->modified);

        $this->travel(1)->hours();
        $this->remittance('tR2', 'We have paid £230.00.');
        $this->check();

        $this->assertFalse(Setting::get('gmail_label_needs_you'));
        $this->assertCount($changes, $this->gmail->modified, 'Nothing added or taken off once it went');
        $this->assertCount(1, $this->audits('gmail.needs_you_off'));
        $this->assertNotContains(NeedsYouLabel::LABEL, $this->gmail->labels, 'Not made again');
    }

    // 43
    public function test_read_only_access_makes_no_label_calls(): void
    {
        Setting::put('gmail_scopes', [GmailClient::READONLY]);
        $this->remittance();
        $check = $this->check();

        $this->assertSame(1, MailEvent::query()->count(), 'The to-do item is still there');
        $this->assertSame([], $this->labelCalls());
        $this->assertSame([0, 0], [$check->labelled, $check->unlabelled]);
        $this->assertSame(0, GmailFlag::query()->count());
    }

    // 43
    public function test_switching_it_off_takes_the_label_off_once_and_then_makes_no_calls(): void
    {
        $id = $this->remittance();
        $this->check();
        $this->assertTrue($this->hasLabel($id));
        $labelId = $this->labelId();

        $this->actingAs(User::factory()->create());
        $this->put('/settings/integrations/gmail', ['label_invoiced' => false, 'label_needs_you' => false])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertFalse(Setting::get('gmail_label_needs_you'));
        $this->assertFalse(AuditEvent::query()->where('action', 'settings.gmail')->latest('id')->first()->after['label_needs_you']);

        $this->gmail->calls = [];
        $this->travel(1)->hours();
        $check = $this->check();
        $this->assertFalse($this->hasLabel($id));
        $this->assertSame(['POST messages/batchModify'], $this->labelCalls(), 'Taken off with the id it knows: no list, never made');
        $this->assertSame([[$id], [$labelId]], [last($this->gmail->modified)['ids'], last($this->gmail->modified)['removeLabelIds']]);
        $this->assertSame([0, 1], [$check->labelled, $check->unlabelled]);
        $this->assertCount(1, $this->audits('gmail.needs_you_removed'));

        $this->gmail->calls = [];
        $this->travel(1)->hours();
        $this->remittance('tR2', 'We have paid £230.00.');
        $this->check();
        $this->assertSame([], $this->labelCalls());

        // A page that doesn't send the switch leaves it as it is.
        $this->put('/settings/integrations/gmail', ['label_invoiced' => false])->assertSessionHasNoErrors();
        $this->assertFalse(Setting::get('gmail_label_needs_you'));
    }

    // Fourth round (deploy check): after a rollback gmail_flags comes back empty while Gmail still shows the label. The
    // emails carrying it are taken as Expend's, once, so the label comes off those no longer wanted (switched on or off).
    public function test_after_a_rollback_the_label_left_in_gmail_comes_off_what_no_longer_wants_it(): void
    {
        $id = $this->remittance();
        $kept = $this->remittance('tR2', 'We have paid £230.00.');
        $this->check();
        $this->assertTrue($this->hasLabel($id));
        $this->assertTrue($this->hasLabel($kept));

        GmailFlag::query()->delete(); // migrate:rollback and migrate again: an empty gmail_flags
        Dismissals::dismiss(MailEvent::query()->where('gmail_message_id', $id)->sole()->todoKey(), null, 'Not relevant');
        $this->travel(1)->hours();
        $check = $this->check();

        $this->assertFalse($this->hasLabel($id));
        $this->assertTrue($this->hasLabel($kept), 'one still wanted keeps it');
        $this->assertSame([0, 1], [$check->labelled, $check->unlabelled]);
        $this->assertSame([MailEvent::query()->where('gmail_message_id', $kept)->sole()->todoKey()], GmailFlag::query()->where('message_id', $kept)->sole()->todo_keys);

        // Once Expend has its record again, Gmail isn't asked which emails carry it.
        $this->gmail->calls = [];
        $this->travel(1)->hours();
        $this->check();
        $this->assertSame([], array_values(array_filter($this->gmail->calls, fn ($c) => str_contains($c, 'labelIds'))));

        // Switched off after a rollback: taken off everything.
        GmailFlag::query()->delete();
        Setting::put('gmail_label_needs_you', false);
        $this->travel(1)->hours();
        $this->check();
        $this->assertFalse($this->hasLabel($kept));
    }

    // Fifth round: the id kept through a rollback is used only while the account connected now has it under Expend's
    // name. The older release may connect another account, whose own label can have that id: it's never taken off.
    public function test_after_a_rollback_and_another_account_the_owners_own_label_with_the_same_id_is_left_alone(): void
    {
        $this->remittance();
        $this->check();
        $aLabel = $this->labelId();
        $this->assertSame($aLabel, Setting::get('gmail_needs_you_label_id'));

        // Rolled back; on the older release you connect another account (it has no account-change reset).
        GmailFlag::query()->delete();
        Setting::put('gmail_account', 'alex.other@example.test');
        $this->gmail->messages = [];
        $this->gmail->labels = [$aLabel => 'Clients/Acme'];
        $own = [];
        foreach (['Acme rider', 'Acme contract', 'Acme site plan'] as $i => $subject) {
            $own[] = $this->gmail->arrive('Sam Producer <sam@acme-events.example.test>', $subject,
                ['thread' => 'tOwn'.$i, 'labels' => ['INBOX', $aLabel], 'at' => now()->subDays(40)->timestamp])['id'];
        }

        $this->travel(1)->hours();
        $this->gmail->calls = [];
        $check = $this->check();

        foreach ($own as $id) {
            $this->assertContains($aLabel, $this->gmail->messages[$id]['labels'], 'Your own label stays on your emails');
        }
        $this->assertSame([], array_values(array_filter($this->gmail->calls, fn ($c) => str_contains($c, 'labelIds='))), 'Not asked which emails carry it');
        $this->assertSame(0, $check->unlabelled);
        $this->assertSame([], $this->audits('gmail.needs_you_off'), 'Not taken as you deleting it');
        $this->assertTrue(NeedsYouLabel::on());
        $this->assertNotSame($aLabel, Setting::get('gmail_needs_you_label_id'), 'The old id is forgotten');
    }

    // Sixth round: a label you renamed in Gmail (Expend uses it by its id) is still Expend's after a rollback, in the
    // same account: it comes off what no longer wants it, and no second "Expend/Needs you" is made.
    public function test_after_a_rollback_a_label_you_renamed_is_still_used_in_the_same_account(): void
    {
        $first = $this->remittance();
        $this->check();
        $labelId = $this->labelId();
        $this->assertSame(FakeGmail::ACCOUNT, Setting::get('gmail_needs_you_label_account'));

        $this->gmail->labels[$labelId] = 'Needs you';
        $this->travel(1)->hours();
        $second = $this->remittance('tR2', 'We have paid £230.00.');
        $this->check();
        $this->assertContains($labelId, $this->gmail->messages[$second]['labels'], 'Still used by its id after the rename');

        GmailFlag::query()->delete(); // rolled back and forward again
        Dismissals::dismiss(MailEvent::query()->where('gmail_message_id', $first)->sole()->todoKey(), null, 'Not relevant');
        $this->travel(1)->hours();
        $this->check();

        $this->assertNotContains($labelId, $this->gmail->messages[$first]['labels'], 'Taken off the one marked not relevant');
        $this->assertContains($labelId, $this->gmail->messages[$second]['labels'], 'Kept on the one still wanted');
        $this->assertSame([$labelId => 'Needs you'], $this->gmail->labels, 'No second label');
        $this->assertSame($labelId, Setting::get('gmail_needs_you_label_id'));
    }

    // Fifth round: deleting the label while rolled back (as the README says, to take it off them all) doesn't switch it
    // off after coming forward again: it's made again for what needs you.
    public function test_a_label_deleted_while_rolled_back_is_made_again_not_switched_off(): void
    {
        $first = $this->remittance();
        $this->check();
        $old = $this->labelId();
        $this->assertTrue($this->hasLabel($first));

        GmailFlag::query()->delete(); // rolled back
        unset($this->gmail->labels[$old]);
        foreach ($this->gmail->messages as $id => $m) {
            $this->gmail->messages[$id]['labels'] = array_values(array_diff($m['labels'], [$old]));
        }

        $this->travel(1)->hours();
        $second = $this->remittance('tR2', 'We have paid £230.00.');
        $this->check();

        $this->assertTrue(NeedsYouLabel::on());
        $this->assertSame([], $this->audits('gmail.needs_you_off'));
        $this->assertNotNull($this->labelId(), 'Made again');
        $this->assertTrue($this->hasLabel($second));
        $this->assertTrue($this->hasLabel($first), 'The remittance still open gets it again');
    }

    // A message Gmail no longer has: noted, and the rest carry on.
    public function test_an_email_deleted_in_gmail_is_noted_and_the_rest_still_get_the_label(): void
    {
        $gone = $this->remittance('tR', 'We have paid £1,380.00.');
        $kept = $this->remittance('tR2', 'We have paid £230.00.');
        $this->gmail->before = function (Request $r) use ($gone) {
            if (str_ends_with(parse_url($r->url(), PHP_URL_PATH), 'messages/batchModify')) {
                unset($this->gmail->messages[$gone]);
            }
        };
        $check = $this->check();
        $this->gmail->before = null;

        $this->assertTrue($this->hasLabel($kept));
        $this->assertSame(1, $check->labelled);
        $row = GmailFlag::query()->where('message_id', $gone)->sole();
        $this->assertSame([null, true], [$row->labelled_at, $row->unlabelled_at !== null]);
        $this->assertSame(['count' => 1, 'messages' => [$kept]], array_intersect_key($this->audits('gmail.needs_you_added')[0]->after, array_flip(['count', 'messages'])));

        // Not asked for again.
        $this->gmail->calls = [];
        $this->travel(1)->hours();
        $this->check();
        $this->assertSame([], $this->gmail->callsTo('messages/batchModify'));
    }

    // Third round: after connecting a different Google account, the emails kept from the one before stay its own: no
    // label call sends their ids to the new account (and no label is made there for them), and their to-do item has
    // no Open in Gmail link into it. Connecting the first account again, they are its own again.
    public function test_another_account_gets_no_label_or_gmail_link_for_the_emails_of_the_one_before(): void
    {
        $id = $this->gmail->arrive('Acme Accounts <accounts@acme-events.example.test>', 'Re: Invoice INV-0042 from Alex Smith', ['thread' => 'tINV',
            'text' => 'Hi Alex, could you add the PO number to this one?'])['id'];
        $this->check();
        $this->assertTrue($this->hasLabel($id));
        $key = MailEvent::query()->sole()->todoKey();
        $this->assertSame(FakeGmail::ACCOUNT, GmailMessage::query()->where('message_id', $id)->value('account'));

        // Another account: its mailbox has none of the first one's emails or labels.
        [$aMessages, $aLabels] = [$this->gmail->messages, $this->gmail->labels];
        [$this->gmail->messages, $this->gmail->labels] = [[], []];
        Setting::put('gmail_account', 'alex.other@example.test');
        GoogleAccountChanged::dispatch(FakeGmail::ACCOUNT, 'alex.other@example.test');
        $this->gmail->calls = [];
        $this->travel(1)->hours();
        $check = $this->check();
        $this->assertSame([], $this->labelCalls(), 'No label made in the new account and no id of the old one sent to it');
        $this->assertSame([0, 0], [$check->labelled, $check->unlabelled]);
        $item = collect(TodoList::build(100)['items'])->firstWhere('key', $key);
        $this->assertStringContainsString('It’s in the Google account you connected before: reply from there', $item['detail']);
        $this->assertSame([], array_filter(array_column($item['actions'], 'href'), fn ($href) => str_starts_with((string) $href, 'https://mail.google.com/')));

        // The first account again: its emails are its own once more.
        [$this->gmail->messages, $this->gmail->labels] = [$aMessages, $aLabels];
        Setting::put('gmail_account', FakeGmail::ACCOUNT);
        GoogleAccountChanged::dispatch('alex.other@example.test', FakeGmail::ACCOUNT);
        $this->travel(1)->hours();
        $this->assertSame(1, $this->check()->labelled);
        $this->assertTrue($this->hasLabel($id));
        $item = collect(TodoList::build(100)['items'])->firstWhere('key', $key);
        $this->assertSame('https://mail.google.com/mail/u/'.FakeGmail::ACCOUNT.'/#all/tINV', $item['actions'][0]['href']);
    }
}
