<?php

namespace Tests\Feature\MailCalendar;

use App\Domain\Gmail\GmailChangeCheck;
use App\Domain\Gmail\GmailClient;
use App\Domain\Jobs\Opportunities;
use App\Domain\Jobs\PoRequests;
use App\Domain\Telegram\Telegram;
use App\Domain\Todo\Fingerprints;
use App\Domain\Todo\TodoActions;
use App\Domain\Todo\TodoList;
use App\Events\GoogleAccountChanged;
use App\Models\AuditEvent;
use App\Models\Client;
use App\Models\Document;
use App\Models\DocumentArrival;
use App\Models\GmailMessage;
use App\Models\Opportunity;
use App\Models\PoRequest;
use App\Models\Setting;
use App\Models\User;
use App\Models\WorkJob;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Invoices\FakeGmail;
use Tests\TestCase;
use ZBateson\MailMimeParser\MailMimeParser;

/**
 * Stage M, M10: the PO request as Expend's own Gmail draft. One draft, To the one person found to ask, in the enquiry's
 * conversation when there is one; never sent by Expend; noticed when you send it from Gmail or delete it.
 */
class PoRequestDraftTest extends TestCase
{
    use RefreshDatabase;

    private FakeGmail $gmail;

    private Client $acme;

    private WorkJob $job;

    private Opportunity $enquiry;

    /** @var array{id:string, thread:string, message_id:string} */
    private array $email;

    /** @var list<array> what was sent to Telegram */
    private array $telegram = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake(['api.telegram.org/*' => function (Request $r) {
            $this->telegram[] = ['url' => $r->url()] + $r->data();

            return Http::response(['ok' => true, 'result' => ['message_id' => count($this->telegram)]]);
        }]);
        Sleep::fake();
        Queue::fake();
        $this->travelTo(CarbonImmutable::parse('2027-03-01 10:05', 'Europe/London'));
        $this->gmail = FakeGmail::install();
        Setting::put('po_found_seeded', true);
        Setting::put('telegram_bot_token', '123:abc');
        Setting::put('telegram_chat_id', '42');
        Setting::put('business_name', 'Sam Taylor Lighting');
        $this->actingAs(User::factory()->create(['name' => 'Sam Taylor']));

        $this->acme = Client::query()->create(['name' => 'Acme Events']);
        $this->job = WorkJob::query()->create(['title' => 'Arena load-in', 'client_id' => $this->acme->id, 'starts_on' => '2027-03-20', 'ends_on' => '2027-03-20', 'status' => 'booked']);
        // The enquiry came by email, in its own Gmail conversation, and Expend kept it.
        $this->email = $this->gmail->arrive('Alex Smith <alex@acme-events.example.test>', 'Crew for the Arena load-in', ['thread' => 'tENQ', 'at' => now()->subDays(9)->timestamp]);
        $doc = Document::query()->create(['source' => 'gmail', 'original_name' => 'Crew for the Arena load-in.eml', 'mime' => 'message/rfc822', 'size' => 10,
            'sha256' => hash('sha256', Str::random(40)), 'stored_path' => 'documents/enq.eml', 'email_from' => 'Alex Smith <alex@acme-events.example.test>',
            'email_subject' => 'Crew for the Arena load-in', 'received_at' => now()->subDays(9), 'text' => 'Are you free?', 'text_status' => 'extracted',
            'kind' => 'email', 'status' => 'extracted']);
        GmailMessage::query()->create(['message_id' => $this->email['id'], 'thread_id' => 'tENQ', 'search' => 'check', 'email_from' => 'Alex Smith <alex@acme-events.example.test>',
            'subject' => 'Crew for the Arena load-in', 'sent_at' => now()->subDays(9), 'document_id' => $doc->id, 'status' => 'stored']);
        $this->enquiry = Opportunity::query()->create(['status' => 'confirmed', 'title' => 'Arena load-in', 'client_id' => $this->acme->id, 'client_name' => 'Acme Events',
            'contact_name' => 'Alex Smith', 'contact_email' => 'alex@acme-events.example.test', 'starts_on' => '2027-03-20', 'ends_on' => '2027-03-20',
            'source' => 'gmail', 'found_by' => 'rules', 'evidence' => [['type' => 'document', 'id' => $doc->id]], 'fingerprint' => 'enq-1',
            'work_job_id' => $this->job->id, 'last_seen_at' => now()->subDays(9)]);
    }

    private function press(): TestResponse
    {
        return $this->from('/jobs/'.$this->job->id)->post('/jobs/'.$this->job->id.'/po-request');
    }

    private function check(): void
    {
        app(GmailChangeCheck::class)->run('hourly');
    }

    /** @return array<string, string> the headers of the draft Expend made, as Gmail took them */
    private function headers(int $n = 0): array
    {
        $raw = (string) base64_decode(strtr((string) $this->gmail->created[$n]['message']['raw'], '-_', '+/'));
        $out = [];
        foreach ((new MailMimeParser)->parse($raw, false)->getAllHeaders() as $h) {
            $out[$h->getName()] ??= (string) $h->getValue();
        }

        return $out;
    }

    private function item(string $key): ?array
    {
        TodoList::forget();

        return collect(TodoList::build(100)['items'])->firstWhere('key', $key);
    }

    private function audits(string $action): array
    {
        return AuditEvent::query()->where('action', $action)->orderBy('id')->get()->all();
    }

    // 49
    public function test_one_draft_to_one_address_in_the_enquirys_conversation_and_never_sent(): void
    {
        $this->press()->assertRedirect('/jobs/'.$this->job->id)
            ->assertSessionHas('success', 'The request is in your Gmail drafts: check it and press Send there.')
            ->assertSessionHas('follow_up', [['label' => 'Open in Gmail', 'href' => 'https://mail.google.com/mail/u/'.FakeGmail::ACCOUNT.'/#all/tENQ']]);

        $this->assertCount(1, $this->gmail->created);
        $this->assertSame('tENQ', $this->gmail->created[0]['message']['threadId']);
        $h = $this->headers();
        $this->assertSame('alex@acme-events.example.test', $h['To'], 'One To, no Cc');
        $this->assertArrayNotHasKey('Cc', $h);
        $this->assertSame('job'.$this->job->id.'/po_request', $h['X-Expend-Ref']);
        $this->assertSame('Re: Crew for the Arena load-in', $h['Subject']);
        $this->assertStringContainsString($this->email['message_id'], $h['In-Reply-To']);
        $this->assertStringContainsString($this->email['message_id'], $h['References']);
        $draft = $this->gmail->draft(array_key_first($this->gmail->drafts));
        $this->assertSame("Hi Alex,\n\nCould you send the PO for Arena load-in on 20 March 2027?\n\nThanks,\nSam Taylor", trim($draft['text']));

        $row = PoRequest::query()->sole();
        $this->assertSame(['drafted', 'alex@acme-events.example.test', 'tENQ', array_key_first($this->gmail->drafts)], [$row->status, $row->to_address, $row->gmail_thread_id, $row->gmail_draft_id]);
        $audit = $this->audits('job.po_request_drafted');
        $this->assertCount(1, $audit);
        $this->assertSame(['WorkJob', $this->job->id], [$audit[0]->subject_type, (int) $audit[0]->subject_id]);
        $this->assertEqualsCanonicalizing(['to' => 'alex@acme-events.example.test', 'thread' => 'tENQ', 'draft' => $row->gmail_draft_id], $audit[0]->after);

        // Pressed again: it's already there. Checked hourly: still a draft. Never sent by Expend.
        $this->press()->assertSessionHas('success', 'It’s already in your Gmail drafts.');
        $this->check();
        $this->assertCount(1, $this->gmail->created);
        $this->assertSame('drafted', $row->fresh()->status);
        $this->assertSame([], $this->gmail->callsTo('drafts/send'));
        $this->assertSame([], $this->gmail->sent());
    }

    // 49: no enquiry conversation with them → a new email
    public function test_with_no_conversation_from_them_its_a_new_email(): void
    {
        $this->enquiry->update(['evidence' => []]);
        $this->press()->assertSessionHas('success');

        $this->assertArrayNotHasKey('threadId', $this->gmail->created[0]['message']);
        $h = $this->headers();
        $this->assertSame('PO for Arena load-in (20 March 2027)', $h['Subject']);
        $this->assertArrayNotHasKey('In-Reply-To', $h);
        $this->assertSame('drafted', PoRequest::query()->sole()->status);
    }

    // 50
    public function test_without_permission_to_write_drafts_its_refused_and_the_email_link_stays(): void
    {
        Setting::put('gmail_scopes', [GmailClient::READONLY]);
        $this->press()->assertSessionHas('error', 'Press Reconnect Google in Settings › Integrations and allow Expend to write drafts to put the request there. Or use “Email it yourself”.');
        $this->assertSame([], $this->gmail->created);
        $this->assertSame(0, PoRequest::query()->count());

        $item = $this->getJson('/opportunities/po-chase?job='.$this->job->id)->assertOk()->json('items.0');
        $this->assertFalse($item['gmail']['can_draft']);
        $this->assertNull($item['gmail']['request']);
        $this->assertStringStartsWith('mailto:alex%40acme-events.example.test?subject=PO%20for%20Arena%20load-in', $item['request']['mailto']);
        $this->assertSame(['job_no_po'], array_column($this->item('no_po:'.$this->job->id)['actions'], 'code'), 'No Gmail button without drafts');
    }

    // 51
    public function test_a_create_that_timed_out_after_gmail_made_it_is_adopted_never_made_twice(): void
    {
        $this->gmail->timeoutAfterCreate = true;
        $this->press()->assertSessionHas('success', 'Gmail didn’t answer in time. If it made the draft, Expend will find it in a few minutes; look in your Gmail drafts.');
        $row = PoRequest::query()->sole();
        $this->assertSame(['pending', null], [$row->status, $row->gmail_draft_id]);
        $this->assertCount(1, $this->gmail->drafts);

        $this->travel(1)->hours();
        $this->check();
        $row->refresh();
        $this->assertSame(['drafted', array_key_first($this->gmail->drafts)], [$row->status, $row->gmail_draft_id]);
        $this->assertSame('system', $this->audits('job.po_request_drafted')[0]->actor);

        $this->press()->assertSessionHas('success', 'It’s already in your Gmail drafts.');
        $this->assertCount(1, $this->gmail->created, 'Never a second draft');
        $this->assertSame(1, PoRequest::query()->count());
    }

    // 51: pressed again before the check
    public function test_pressing_again_after_a_timeout_finds_the_draft_gmail_made(): void
    {
        $this->gmail->timeoutAfterCreate = true;
        $this->press();
        $this->press()->assertSessionHas('success', 'It’s already in your Gmail drafts.');

        $this->assertCount(1, $this->gmail->created);
        $this->assertSame('drafted', PoRequest::query()->sole()->status);
    }

    // 52
    public function test_sent_from_gmail_is_noted_and_a_reply_in_its_conversation_is_kept(): void
    {
        $this->press();
        $row = PoRequest::query()->sole();
        $this->travel(2)->hours();
        $sent = $this->gmail->sendByHand($row->gmail_draft_id);
        $this->check();

        $row->refresh();
        $this->assertSame(['sent', '2027-03-01 12:05'], [$row->status, $row->sent_at->setTimezone('Europe/London')->format('Y-m-d H:i')]);
        $this->assertNotNull($row->rfc_message_id);
        $audit = $this->audits('job.po_request_sent');
        $this->assertCount(1, $audit);
        $this->assertSame(['system', 'Sent from your Gmail', $this->job->id], [$audit[0]->actor, $audit[0]->reason, (int) $audit[0]->subject_id]);
        $this->assertSame([], $this->gmail->callsTo('drafts/send'), 'You sent it, not Expend');
        $this->assertSame('tENQ', $sent['threadId']);

        // Their reply, in the request's conversation, is kept as a reply to the PO request.
        $this->travel(1)->hours();
        $reply = $this->gmail->arrive('Alex Smith <alex@acme-events.example.test>', 'Re: Crew for the Arena load-in', ['thread' => 'tENQ', 'text' => 'PO 4471 attached.']);
        $this->check();
        $kept = GmailMessage::query()->where('message_id', $reply['id'])->sole();
        $this->assertSame('po_request', DocumentArrival::query()->where('document_id', $kept->document_id)->value('reason'));

        // The item now says you asked.
        $this->assertStringContainsString('Ask Alex Smith at Acme Events for it: you asked on 1 Mar.', $this->item('no_po:'.$this->job->id)['detail']);
    }

    // 52
    public function test_deleted_from_your_drafts_is_noted_and_it_can_be_asked_again(): void
    {
        $this->press();
        $row = PoRequest::query()->sole();
        $this->gmail->deleteByHand($row->gmail_draft_id);
        $this->travel(1)->hours();
        $this->check();

        $this->assertSame('deleted', $row->fresh()->status);
        $audit = $this->audits('job.po_request_deleted');
        $this->assertCount(1, $audit);
        $this->assertSame(['system', $this->job->id], [$audit[0]->actor, (int) $audit[0]->subject_id]);
        $this->assertSame([], $this->audits('job.po_request_sent'));
        $this->assertSame('deleted', $this->getJson('/opportunities/po-chase?job='.$this->job->id)->json('items.0.gmail.request.status'));

        $this->press()->assertSessionHas('success', 'The request is in your Gmail drafts: check it and press Send there.');
        $this->assertCount(2, $this->gmail->created);
        $this->assertSame(['deleted', 'drafted'], PoRequest::query()->orderBy('id')->pluck('status')->all());
    }

    public function test_switching_google_accounts_and_back_opens_the_request_again_and_asking_again_makes_no_second_draft(): void
    {
        $this->press();
        $row = PoRequest::query()->sole();
        $audits = AuditEvent::query()->count();

        // Account A → B: closed as the other account's, and the job can be asked for from B.
        Setting::put('gmail_account', 'alex.other@example.test');
        GoogleAccountChanged::dispatch(FakeGmail::ACCOUNT, 'alex.other@example.test');
        $this->assertSame('old_account', $row->fresh()->status);
        $this->assertNull(PoRequests::open($this->job->id));
        $this->assertSame([FakeGmail::ACCOUNT => ['invoice_emails' => [], 'po_requests' => [$row->id]]], Setting::get('gmail_drafts_elsewhere'));

        // B → A (written in capitals this time): the request in A's drafts is open again, as it was.
        Setting::put('gmail_account', FakeGmail::ACCOUNT);
        GoogleAccountChanged::dispatch('alex.other@example.test', strtoupper(FakeGmail::ACCOUNT));
        $this->assertSame(['drafted', null], [$row->fresh()->status, $row->fresh()->error]);
        $this->assertSame($row->id, PoRequests::open($this->job->id)?->id);
        $this->assertSame([], Setting::get('gmail_drafts_elsewhere'));
        $this->assertSame($audits, AuditEvent::query()->count(), 'No draft changed: nothing in the audit log');

        // Asking again finds it in A's drafts: no second draft.
        $this->press()->assertSessionHas('success', 'It’s already in your Gmail drafts.');
        $this->assertCount(1, $this->gmail->created);
        $this->assertSame(['drafted'], PoRequest::query()->pluck('status')->all());
    }

    public function test_back_in_the_first_account_its_own_request_opens_and_the_one_asked_from_the_other_is_closed(): void
    {
        $this->press();
        $first = PoRequest::query()->sole();
        Setting::put('gmail_account', 'alex.other@example.test');
        GoogleAccountChanged::dispatch(FakeGmail::ACCOUNT, 'alex.other@example.test');
        // Asked again from B (the fake Gmail stands in for B's drafts).
        $this->press();
        $second = PoRequest::query()->whereKeyNot($first->id)->sole();

        Setting::put('gmail_account', FakeGmail::ACCOUNT);
        GoogleAccountChanged::dispatch('alex.other@example.test', FakeGmail::ACCOUNT);

        $this->assertSame(['drafted', 'old_account'], [$first->fresh()->status, $second->fresh()->status], 'A’s own draft is open again; B’s is in B');
        $this->assertSame($first->id, PoRequests::open($this->job->id)?->id);
        $this->assertSame(['alex.other@example.test' => ['invoice_emails' => [], 'po_requests' => [$second->id]]], Setting::get('gmail_drafts_elsewhere'));
    }

    // 53
    public function test_the_to_do_button_from_telegram_works_with_its_fingerprint_and_is_refused_after_the_contact_changed(): void
    {
        $data = Telegram::callbackData('po_request', (string) $this->job->id);
        $this->assertMatchesRegularExpression('/^t\|po_request\|\d+\|[0-9a-f]{6}$/', $data);

        // The contact changed after the button was sent: refused, nothing made.
        $this->enquiry->update(['contact_email' => 'jo@acme-events.example.test', 'contact_name' => 'Jo Bloggs']);
        Telegram::handleButton(['id' => 'q1', 'data' => $data, 'message' => ['message_id' => 7, 'chat' => ['id' => 42], 'date' => now()->timestamp, 'text' => 'No PO: Arena load-in']], app(TodoActions::class));
        $this->assertSame([], $this->gmail->created);
        $answer = collect($this->telegram)->first(fn ($m) => str_contains($m['url'], 'answerCallbackQuery'));
        $this->assertStringContainsString('This has changed since this message, so nothing was done', $answer['text']);

        // A button for the contact as it is now works: one draft, To them, audited as yours from Telegram.
        $this->telegram = [];
        $data = Telegram::callbackData('po_request', (string) $this->job->id);
        Telegram::handleButton(['id' => 'q2', 'data' => $data, 'message' => ['message_id' => 8, 'chat' => ['id' => 42], 'date' => now()->timestamp, 'text' => 'No PO: Arena load-in']], app(TodoActions::class));
        $this->assertCount(1, $this->gmail->created);
        $this->assertSame('jo@acme-events.example.test', $this->headers()['To']);
        $answer = collect($this->telegram)->first(fn ($m) => str_contains($m['url'], 'answerCallbackQuery'));
        $this->assertSame('✓ The request is in your Gmail drafts: check it and press Send there.', $answer['text']);
        $edit = collect($this->telegram)->first(fn ($m) => str_contains($m['url'], 'editMessageText'));
        $thread = PoRequest::query()->sole()->gmail_thread_id;
        // On Telegram the button names no account: the chat never holds an email address (third round).
        $this->assertSame([[['text' => 'Open in Gmail', 'url' => 'https://mail.google.com/mail/u/0/#all/'.$thread]]], $edit['reply_markup']['inline_keyboard'], 'A new email: its own conversation');
        $audit = $this->audits('job.po_request_drafted')[0];
        $this->assertSame('you', $audit->actor, 'Your press, from Telegram');
        $this->assertStringNotContainsString('@', json_encode(array_column($this->telegram, 'text')));

        // Pressed again (the old button): it's settled, so it's told it's already done, nothing new.
        $this->assertTrue(Fingerprints::settled('po_request', (string) $this->job->id));
    }

    // 54
    public function test_the_no_po_item_names_who_to_ask_without_an_address(): void
    {
        $item = $this->item('no_po:'.$this->job->id);
        $this->assertSame('20 Mar 2027. Ask Alex Smith at Acme Events for it: the request is ready to put in your Gmail drafts.', $item['detail']);
        $this->assertStringNotContainsString('@', $item['detail']);
        $this->assertSame([['po_request', 'Ask for it in Gmail'], ['job_no_po', 'No PO needed']], array_map(fn ($a) => [$a['code'], $a['label']], $item['actions']));

        $this->press();
        $item = $this->item('no_po:'.$this->job->id);
        $this->assertSame('20 Mar 2027. Ask Alex Smith at Acme Events for it: it’s in your Gmail drafts, ready to send.', $item['detail']);
        // Not offered again while one is in your drafts; the words say it's there, so one tap opens it.
        $this->assertSame([['link', 'Open in Gmail'], ['job_no_po', 'No PO needed']], array_map(fn ($a) => [$a['code'], $a['label']], $item['actions']));
        $this->assertSame(PoRequests::link(PoRequest::query()->sole()), $item['actions'][0]['href']);
        // In the account Expend reads, whichever account the browser signed in first (third round).
        $this->assertStringStartsWith('https://mail.google.com/mail/u/'.FakeGmail::ACCOUNT.'/#', $item['actions'][0]['href']);

        // Without anyone to ask.
        $other = Client::query()->create(['name' => 'Smith Productions']);
        $lone = WorkJob::query()->create(['title' => 'Spring launch', 'client_id' => $other->id, 'starts_on' => '2027-03-25', 'ends_on' => '2027-03-25', 'status' => 'booked']);
        $item = $this->item('no_po:'.$lone->id);
        $this->assertSame('25 Mar 2027. No one found to ask: link the PO email or attachment, add the number, or mark it not needed.', $item['detail']);
        $this->assertSame(['job_no_po'], array_column($item['actions'], 'code'));
        $this->from('/jobs/'.$lone->id)->post('/jobs/'.$lone->id.'/po-request')
            ->assertSessionHas('error', 'No one found to ask: add the client’s email on the client, or link the PO email to the job.');
    }

    // Third round: a client on a free-mail address. With that address on the client, the booking email it sent about the
    // job is the client's own (a free-mail domain is never a company's), so it's who to ask; and a client with no email
    // from them at all is asked at the email on the client, as the refusal's words say.
    public function test_a_client_on_a_free_mail_address_is_asked_at_its_own_address(): void
    {
        $crew = Client::query()->create(['name' => 'Acme Crew Hire', 'billing_email' => 'Alex Smith <acme.events.crew.example.test@gmail.com>']);
        $job = WorkJob::query()->create(['title' => 'Gala dinner', 'client_id' => $crew->id, 'starts_on' => '2027-03-22', 'ends_on' => '2027-03-22', 'status' => 'booked']);
        $from = 'Alex Smith <acme.events.crew.example.test@gmail.com>';
        $mail = $this->gmail->arrive($from, 'Gala dinner booking', ['thread' => 'tGALA', 'at' => now()->subDays(3)->timestamp, 'text' => 'Hi Sam, confirming you for the Gala dinner on 22 March.']);
        $doc = Document::query()->create(['source' => 'gmail', 'original_name' => 'Gala dinner booking.eml', 'mime' => 'message/rfc822', 'size' => 10,
            'sha256' => hash('sha256', 'gala'), 'stored_path' => 'documents/gala.eml', 'email_from' => $from, 'email_subject' => 'Gala dinner booking',
            'received_at' => now()->subDays(3), 'text' => "Hi Sam, confirming you for the Gala dinner on 22 March.\n\nAlex Smith", 'text_status' => 'extracted',
            'kind' => 'email', 'status' => 'extracted', 'work_job_id' => $job->id, 'job_linked_by' => 'you']);
        GmailMessage::query()->create(['message_id' => $mail['id'], 'thread_id' => 'tGALA', 'search' => 'check', 'email_from' => $from, 'subject' => 'Gala dinner booking',
            'sent_at' => now()->subDays(3), 'document_id' => $doc->id, 'status' => 'stored']);

        $contact = app(Opportunities::class)->poChase(null, 365, [$job->id])[0]['contact'];
        $this->assertSame(['Alex Smith', 'job_document', $doc->id], [$contact['name'], $contact['from'], $contact['document_id']], 'The sender of the job’s email');
        $item = $this->item('no_po:'.$job->id);
        $this->assertSame([['po_request', 'Ask for it in Gmail'], ['job_no_po', 'No PO needed']], array_map(fn ($a) => [$a['code'], $a['label']], $item['actions']));
        $this->from('/jobs/'.$job->id)->post('/jobs/'.$job->id.'/po-request')->assertSessionMissing('error');
        $this->assertSame('acme.events.crew.example.test@gmail.com', PoRequest::query()->where('work_job_id', $job->id)->sole()->to_address);
        $this->assertSame('tGALA', PoRequest::query()->where('work_job_id', $job->id)->sole()->gmail_thread_id, 'In the booking’s conversation');

        // Only the email on the client: that one, said to be from there.
        $other = Client::query()->create(['name' => 'Smith Productions', 'billing_email' => 'Sam Producer <bookings@smith-productions.example.test>']);
        $lone = WorkJob::query()->create(['title' => 'Spring launch', 'client_id' => $other->id, 'starts_on' => '2027-03-25', 'ends_on' => '2027-03-25', 'status' => 'booked']);
        $contact = app(Opportunities::class)->poChase(null, 365, [$lone->id])[0]['contact'];
        $this->assertSame(['Sam Producer', 'bookings@smith-productions.example.test', 'client_email', true], [$contact['name'], $contact['email'], $contact['from'], $contact['verified']]);
        $this->assertSame(['po_request', 'job_no_po'], array_column($this->item('no_po:'.$lone->id)['actions'], 'code'));
        $this->assertStringContainsString("client_email: 'the email on the client'", (string) file_get_contents(resource_path('js/components/po-chase.tsx')));
    }

    // The job page shows the last request.
    public function test_the_job_page_has_the_request_and_its_link(): void
    {
        $this->get('/jobs/'.$this->job->id)->assertInertia(fn ($p) => $p->where('po_request', null));
        $this->press();
        $this->get('/jobs/'.$this->job->id)->assertInertia(fn ($p) => $p->where('po_request.status', 'drafted')
            ->where('po_request.link', 'https://mail.google.com/mail/u/'.FakeGmail::ACCOUNT.'/#all/tENQ')->where('po_request.sent_at', null));
        $item = $this->getJson('/opportunities/po-chase?job='.$this->job->id)->json('items.0');
        $this->assertSame([true, 'drafted'], [$item['gmail']['can_draft'], $item['gmail']['request']['status']]);
    }
}
