<?php

namespace Tests\Feature\MailCalendar;

use App\Domain\Gmail\ConversationFetch;
use App\Domain\Gmail\GmailChangeCheck;
use App\Domain\Gmail\GmailScanner;
use App\Domain\Jobs\JobGatherer;
use App\Models\Client;
use App\Models\Document;
use App\Models\DocumentArrival;
use App\Models\GmailMessage;
use App\Models\JobFind;
use App\Models\Setting;
use App\Models\WorkJob;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Tests\Feature\Invoices\FakeGmail;
use Tests\TestCase;

/**
 * Stage M, M4: the rest of a job's email conversation is kept (once a day per conversation at most), and proposed for
 * the job, never linked on being in the conversation alone; "Not this" sticks.
 */
class ConversationFetchTest extends TestCase
{
    use RefreshDatabase;

    private FakeGmail $gmail;

    private WorkJob $job;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Sleep::fake();
        $this->travelTo(CarbonImmutable::parse('2027-03-01 12:00:00', 'Europe/London'));
        $this->gmail = FakeGmail::install();
        Setting::put('po_found_seeded', true);
        $acme = Client::query()->create(['name' => 'Acme Events', 'billing_email' => 'accounts@acme-events.example.test']);
        $this->job = WorkJob::query()->create(['title' => 'Arena load-in', 'client_id' => $acme->id, 'starts_on' => '2027-03-10', 'ends_on' => '2027-03-11',
            'location' => 'Leeds Arena', 'po_number' => '4471', 'status' => 'booked']);
    }

    /** The job's email (its PO number in it), kept and linked by the rules; and the rest of its conversation. */
    private function conversation(): array
    {
        $first = $this->gmail->arrive('Acme Producer <producer@acme-events.example.test>', 'Crew booking', ['thread' => 'tA', 'text' => 'Hi Alex, PO 4471 is yours for the Arena load-in.', 'at' => now()->subDays(6)->timestamp]);
        app(GmailScanner::class)->store($first['id'], 'check', 'client');
        app(JobGatherer::class)->gather($this->job, false);
        // Someone else copied in: nothing in it names the job, its client or its dates.
        $reply = $this->gmail->arrive('Crew Desk <crew@venue.example.test>', 'Re: Crew booking', ['thread' => 'tA', 'text' => 'Great, see you there. Parking pass attached.', 'files' => ['pass.pdf' => 'x'], 'at' => now()->subDays(5)->timestamp]);
        $mine = $this->gmail->arrive('Alex Smith <'.FakeGmail::ACCOUNT.'>', 'Re: Crew booking', ['thread' => 'tA', 'labels' => ['SENT'], 'text' => 'Thanks!', 'at' => now()->subDays(5)->timestamp]);
        $fromMe = $this->gmail->arrive('Alex Smith <'.FakeGmail::ACCOUNT.'>', 'Re: Crew booking', ['thread' => 'tA', 'text' => 'Note to self', 'at' => now()->subDays(4)->timestamp]);

        return [$first, $reply, $mine, $fromMe];
    }

    // 25
    public function test_the_conversation_is_kept_once_a_day_and_proposed_never_linked(): void
    {
        [$first, $reply, $mine, $fromMe] = $this->conversation();
        $linked = Document::query()->whereNull('parent_id')->where('work_job_id', $this->job->id)->sole();
        $this->assertSame('rules', $linked->job_linked_by);

        $this->assertSame(1, app(ConversationFetch::class)->run());

        $this->assertSame(['GET threads/tA'], array_map(fn ($c) => strtok($c, '?'), $this->gmail->callsTo('threads/')));
        $kept = GmailMessage::query()->where('message_id', $reply['id'])->sole();
        $this->assertSame(['thread', 'stored'], [$kept->search, $kept->status]);
        $this->assertSame('same_conversation', DocumentArrival::query()->where('document_id', $kept->document_id)->sole()->reason);
        $this->assertFalse(GmailMessage::query()->whereIn('message_id', [$mine['id'], $fromMe['id']])->exists(), 'Sent mail and your own are left alone');
        $this->assertSame(0, GmailMessage::query()->where('thread_id', 'tA')->whereNull('thread_checked_at')->count());

        // Once a day: not again within 24 hours, again after.
        $this->assertSame(0, app(ConversationFetch::class)->run());
        $this->travel(25)->hours();
        $this->assertSame(1, app(ConversationFetch::class)->run());
        $this->assertCount(2, $this->gmail->callsTo('threads/'));

        // Proposed for the job, never linked for being in the conversation.
        app(JobGatherer::class)->gather($this->job->fresh(), false);
        $doc = Document::query()->find($kept->document_id);
        $this->assertNull($doc->work_job_id);
        $find = JobFind::query()->where('work_job_id', $this->job->id)->where('type', 'document')->where('ref', (string) $doc->id)->sole();
        $this->assertSame(['possible', 'In the same email conversation as “Crew booking”'], [$find->status, $find->detail]);

        // Not this sticks.
        app(JobGatherer::class)->reject($find);
        app(JobGatherer::class)->gather($this->job->fresh(), false);
        $this->assertSame('rejected', $find->fresh()->status);
        $this->assertNull($doc->fresh()->work_job_id);
        $this->assertSame($first['thread'], $kept->thread_id);
    }

    public function test_a_reply_with_the_po_number_links_by_the_firm_rule_as_any_email_would(): void
    {
        $this->conversation();
        $po = $this->gmail->arrive('Acme Accounts <accounts@acme-events.example.test>', 'Re: Crew booking', ['thread' => 'tA', 'text' => 'Formal PO 4471 attached.', 'at' => now()->subDays(3)->timestamp]);

        app(ConversationFetch::class)->run();
        app(JobGatherer::class)->gather($this->job->fresh(), false);

        $doc = Document::query()->find(GmailMessage::query()->where('message_id', $po['id'])->value('document_id'));
        $this->assertSame([$this->job->id, 'rules'], [$doc->work_job_id, $doc->job_linked_by]);
    }

    public function test_only_jobs_worth_following_and_a_gone_conversation_is_marked_looked_at(): void
    {
        $this->conversation();
        $this->job->update(['status' => 'cancelled']);
        $this->assertSame([], app(ConversationFetch::class)->threads());

        $this->job->update(['status' => 'done', 'starts_on' => '2026-10-01', 'ends_on' => '2026-10-01']);
        $this->assertSame([], app(ConversationFetch::class)->threads(), 'Finished more than 120 days ago');

        $this->job->update(['starts_on' => '2027-03-10', 'ends_on' => '2027-03-11']);
        foreach (array_keys($this->gmail->messages) as $id) {
            if ($this->gmail->messages[$id]['threadId'] === 'tA') {
                unset($this->gmail->messages[$id]);
            }
        }
        $this->assertSame(1, app(ConversationFetch::class)->run());
        $this->assertNotNull(GmailMessage::query()->where('thread_id', 'tA')->value('thread_checked_at'));
        $this->assertSame([], app(ConversationFetch::class)->threads());
    }

    public function test_the_hourly_check_fetches_conversations_and_counts_them(): void
    {
        Queue::fake();
        $this->conversation();
        Setting::put('gmail_history_id', (string) $this->gmail->historyId);

        $run = app(GmailChangeCheck::class)->run('hourly');

        $this->assertSame(1, $run->threads);
        $this->assertSame($run->id, DocumentArrival::query()->where('reason', 'same_conversation')->sole()->mail_check_id);
    }
}
