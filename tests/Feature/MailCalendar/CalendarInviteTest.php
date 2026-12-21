<?php

namespace Tests\Feature\MailCalendar;

use App\Domain\Ai\DocumentReader;
use App\Domain\Calendar\CalendarReader;
use App\Domain\Calendar\InviteReader;
use App\Domain\Documents\NotRead;
use App\Domain\Gmail\GmailScanner;
use App\Domain\Invoices\BookingThread;
use App\Domain\Verification\Verifier;
use App\Jobs\ReadDocument;
use App\Models\AuditEvent;
use App\Models\CalendarEvent;
use App\Models\CalendarInvite;
use App\Models\CalendarJobLink;
use App\Models\Document;
use App\Models\Invoice;
use App\Models\Setting;
use App\Models\User;
use App\Models\WorkJob;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Tests\TestCase;

/**
 * Stage C, C3 (design tests 33-37): invitation files in emails are read exactly, never by AI (they list every guest).
 * Each entry in one is a calendar_invites row keyed as the calendar keys it, so when the entry is on a job you or the
 * rules made, the email and its file go on that job and its conversation is the invoice's booking thread. A
 * cancellation changes nothing by itself; a broken file stays a plain document.
 */
class CalendarInviteTest extends TestCase
{
    use RefreshDatabase;

    private const ME = FakeCalendar::ACCOUNT;

    private const ORGANISER = 'Jo Brown <jo@acme-events.example.test>';

    private const UID = 'acme-awards-2027@acme-events.example.test';

    private const OUTLOOK_UID = '040000008200E00074C5B7101A82E0080000000080E1F1A0B7E3DA01000000000000000010000000F6E4B1C2D3A4B5C6D7E8F9A0B1C2D3E4';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Sleep::fake();
        Queue::fake();
        Carbon::setTestNow(CarbonImmutable::parse('2027-03-01 12:00:00'));
        Setting::put('job_finder_auto', false);
        Setting::put('po_found_seeded', true);
        Setting::put('anthropic_api_key', 'test-key');
        Setting::put('ai_extraction', 'on');
        $this->actingAs(User::factory()->create(['name' => 'Alex Smith', 'email' => 'alex@example.test']));
    }

    /** Google's invitation file for "Acme Awards" on Fri 12 Mar 2027, 08:00-18:00, with two guests. */
    private function ics(string $method = 'REQUEST', string $uid = self::UID, string $extra = ''): string
    {
        return "BEGIN:VCALENDAR\r\nPRODID:-//Google Inc//Google Calendar 70.9054//EN\r\nVERSION:2.0\r\nCALSCALE:GREGORIAN\r\nMETHOD:{$method}\r\n"
            ."BEGIN:VEVENT\r\nDTSTART:20270312T080000Z\r\nDTEND:20270312T180000Z\r\nDTSTAMP:20270301T115500Z\r\n"
            ."ORGANIZER;CN=Jo Brown:mailto:jo@acme-events.example.test\r\nUID:{$uid}\r\n"
            ."ATTENDEE;CUTYPE=INDIVIDUAL;ROLE=REQ-PARTICIPANT;PARTSTAT=NEEDS-ACTION;CN=Alex Smith;X-NUM-GUESTS=0:mailto:alex@example.test\r\n"
            ."ATTENDEE;CUTYPE=INDIVIDUAL;ROLE=REQ-PARTICIPANT;PARTSTAT=ACCEPTED;CN=Sam Jones;X-NUM-GUESTS=0:mailto:sam.jones@crew.example.test\r\n"
            ."DESCRIPTION:Crew call at 8am. Questions to sam.jones@crew.example.test\r\nLOCATION:Arena Hall\\, Leeds\r\nSEQUENCE:0\r\n"
            .'STATUS:'.($method === 'CANCEL' ? 'CANCELLED' : 'CONFIRMED')."\r\nSUMMARY:Acme Awards\r\nTRANSP:OPAQUE\r\n{$extra}END:VEVENT\r\nEND:VCALENDAR\r\n";
    }

    /** An invitation email as Google sends it: the file inline and as invite.ics. Kept by the hourly check. */
    private function arrives(FakeCalendar $g, string $ics, string $subject = 'Invitation: Acme Awards @ Fri 12 Mar 2027 08:00 - 18:00 (GMT)'): array
    {
        $m = $g->gmail->arrive(self::ORGANISER, $subject, [
            'text' => 'You have been invited to Acme Awards. Guests: Sam Jones <sam.jones@crew.example.test>',
            'calendar' => $ics, 'files' => ['invite.ics' => $ics],
        ]);
        app(GmailScanner::class)->store($m['id'], 'check', 'invite');

        return $m;
    }

    private function email(): Document
    {
        return Document::query()->whereNull('parent_id')->where('kind', 'email')->latest('id')->firstOrFail();
    }

    /** The entry in your calendar (Google's reading), on a booked job you linked. */
    private function entryOnJob(FakeCalendar $g, string $uid = self::UID, string $by = 'you'): WorkJob
    {
        $g->timed(self::ME, 'Acme Awards', '2027-03-12 08:00', '2027-03-12 18:00', ['iCalUID' => $uid]);
        $result = (new CalendarReader)->run('schedule', CalendarReader::BUDGET);
        $this->assertTrue($result['ok'], $result['message']);
        $key = CalendarEvent::keyFor($uid, null);
        $row = CalendarEvent::query()->where('event_key', $key)->firstOrFail();
        $job = WorkJob::query()->create(['title' => 'Acme Awards', 'starts_on' => '2027-03-12', 'ends_on' => '2027-03-12', 'status' => 'booked']);
        CalendarJobLink::query()->create(['event_key' => $key, 'event_uid' => $uid, 'event_starts_at' => $row->getRawOriginal('starts_at'),
            'summary' => 'Acme Awards', 'work_job_id' => $job->id, 'linked_by' => $by]);

        return $job;
    }

    // 33
    public function test_33_googles_invitation_is_one_row_per_entry_never_read_by_ai_and_its_text_has_no_addresses(): void
    {
        $g = FakeCalendar::install();
        $m = $this->arrives($g, $this->ics());

        $email = $this->email();
        $invites = CalendarInvite::query()->get();
        $this->assertCount(1, $invites, 'One row for the entry, though the email carries the file twice');
        $invite = $invites[0];
        $this->assertSame(['REQUEST', self::UID, null, CalendarEvent::keyFor(self::UID, null)], [$invite->method, $invite->uid, $invite->recurrence_id, $invite->event_key]);
        $this->assertSame(['Acme Awards', 'Arena Hall, Leeds', 'CONFIRMED', 0], [$invite->summary, $invite->location, $invite->status, $invite->sequence]);
        $this->assertSame(['2027-03-12 08:00:00', '2027-03-12 18:00:00', false], [$invite->starts_at->format('Y-m-d H:i:s'), $invite->ends_at->format('Y-m-d H:i:s'), $invite->all_day]);
        $this->assertSame('acme-events.example.test', $invite->organiser_domain);
        $this->assertSame([$email->id, $m['thread']], [$invite->email_document_id, $invite->gmail_thread_id]);
        $this->assertNull($invite->work_job_id, 'No job has the entry');

        $file = Document::query()->whereKey($invite->document_id)->sole();
        $this->assertSame($email->id, $file->parent_id);
        $this->assertSame('other', $file->kind);
        $this->assertSame("Invitation: Acme Awards\nWhen: Fri 12 Mar 2027, 08:00–18:00\nWhere: Arena Hall, Leeds\nFrom: acme-events.example.test\nCrew call at 8am. Questions to [email]", $file->text);
        foreach (Document::query()->where('parent_id', $email->id)->get() as $part) {
            if (str_ends_with($part->original_name, '.ics') || str_starts_with((string) $part->mime, 'text/calendar') || $part->mime === 'application/ics') {
                $this->assertStringNotContainsString('@', (string) $part->text, 'No address in an invitation file’s text');
                $this->assertSame([NotRead::STATUS, NotRead::INVITE], [$part->status, $part->error], 'Read exactly: no AI read needed');
                Queue::assertNotPushed(ReadDocument::class, fn (ReadDocument $job) => $job->documentId === $part->id);
            }
        }
        // Never read with AI, even when asked: it lists every guest.
        (new ReadDocument($file->id))->handle(app(DocumentReader::class), app(Verifier::class));
        $this->assertSame(NotRead::STATUS, $file->fresh()->status);
        $this->assertNull($file->fresh()->extraction);
    }

    // 34
    public function test_34_an_invitation_for_an_entry_on_a_job_goes_on_the_job_and_its_conversation_is_the_booking_thread(): void
    {
        $g = FakeCalendar::install();
        $job = $this->entryOnJob($g);
        $m = $this->arrives($g, $this->ics());

        $email = $this->email();
        $invite = CalendarInvite::query()->sole();
        $file = Document::query()->whereKey($invite->document_id)->sole();
        $this->assertSame([$job->id, 'rules'], [$email->work_job_id, $email->job_linked_by]);
        $this->assertSame([$job->id, 'rules'], [$file->work_job_id, $file->job_linked_by]);
        $this->assertSame([$job->id, 'rules'], [$invite->work_job_id, $invite->linked_by]);
        $reasons = AuditEvent::query()->where('action', 'document.job_linked')->pluck('reason')->unique()->values()->all();
        $this->assertSame(['The invitation for your calendar entry “Acme Awards”, which is on this job'], $reasons);
        $audit = AuditEvent::query()->where('action', 'calendar.invite_linked')->sole();
        $this->assertSame(['matcher', $invite->id], [$audit->actor, $audit->subject_id]);

        $invoice = Invoice::query()->create(['status' => 'draft', 'work_job_id' => $job->id, 'currency' => 'GBP', 'total_minor' => 0, 'bill_to_name' => 'Acme Events']);
        $candidates = app(BookingThread::class)->candidates($invoice);
        $this->assertSame([[$m['thread'], 'invite', 'Acme Awards']], array_map(fn ($c) => [$c['thread_id'], $c['how'], $c['summary'] ?? null], $candidates));

        // You said Not this: the rules never put them back.
        $email->update(['work_job_id' => null, 'job_linked_by' => null, 'job_rejected' => [$job->id]]);
        $file->update(['work_job_id' => null, 'job_linked_by' => null, 'job_rejected' => [$job->id]]);
        $invite->update(['work_job_id' => null, 'linked_by' => null]);
        InviteReader::linkEmail($email->fresh());
        $this->assertSame([null, null, null], [$email->fresh()->work_job_id, $file->fresh()->work_job_id, $invite->fresh()->work_job_id]);
        $this->assertSame(1, AuditEvent::query()->where('action', 'calendar.invite_linked')->count());
    }

    // 34: an entry the AI put on a job leaves the invitation where it is
    public function test_34_an_entry_the_ai_put_on_a_job_links_nothing(): void
    {
        $g = FakeCalendar::install();
        $this->entryOnJob($g, self::UID, 'ai');
        $this->arrives($g, $this->ics());

        $this->assertNull($this->email()->work_job_id);
        $this->assertNull(CalendarInvite::query()->sole()->work_job_id);
        $this->assertSame(0, AuditEvent::query()->where('action', 'calendar.invite_linked')->count());
    }

    // 35
    public function test_35_an_outlook_invitation_with_a_long_uid_matches_the_calendars_entry(): void
    {
        $g = FakeCalendar::install();
        $job = $this->entryOnJob($g, self::OUTLOOK_UID);
        $ics = "BEGIN:VCALENDAR\r\nMETHOD:REQUEST\r\nPRODID:Microsoft Exchange Server 2010\r\nVERSION:2.0\r\n"
            ."BEGIN:VTIMEZONE\r\nTZID:GMT Standard Time\r\nBEGIN:STANDARD\r\nDTSTART:16010101T020000\r\nTZOFFSETFROM:+0100\r\nTZOFFSETTO:+0000\r\n"
            ."RRULE:FREQ=YEARLY;INTERVAL=1;BYDAY=-1SU;BYMONTH=10\r\nEND:STANDARD\r\nBEGIN:DAYLIGHT\r\nDTSTART:16010101T010000\r\nTZOFFSETFROM:+0000\r\n"
            ."TZOFFSETTO:+0100\r\nRRULE:FREQ=YEARLY;INTERVAL=1;BYDAY=-1SU;BYMONTH=3\r\nEND:DAYLIGHT\r\nEND:VTIMEZONE\r\n"
            ."BEGIN:VEVENT\r\nORGANIZER;CN=Jo Brown:mailto:jo@acme-events.example.test\r\n"
            ."ATTENDEE;ROLE=REQ-PARTICIPANT;PARTSTAT=NEEDS-ACTION;RSVP=TRUE;CN=Alex Smith:mailto:alex@example.test\r\n"
            ."DESCRIPTION;LANGUAGE=en-GB:Crew call 8am.\r\nUID:".self::OUTLOOK_UID."\r\nSUMMARY;LANGUAGE=en-GB:Acme Awards\r\n"
            ."DTSTART;TZID=GMT Standard Time:20270312T080000\r\nDTEND;TZID=GMT Standard Time:20270312T180000\r\nCLASS:PUBLIC\r\nPRIORITY:5\r\n"
            ."DTSTAMP:20270301T115500Z\r\nTRANSP:OPAQUE\r\nSTATUS:CONFIRMED\r\nSEQUENCE:0\r\nLOCATION;LANGUAGE=en-GB:Arena Hall\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
        $m = $g->gmail->arrive(self::ORGANISER, 'Acme Awards', ['files' => ['invite.ics' => $ics]]);
        app(GmailScanner::class)->store($m['id'], 'check', 'invite');

        $invite = CalendarInvite::query()->sole();
        $this->assertSame(CalendarEvent::keyFor(self::OUTLOOK_UID, null), $invite->event_key);
        $this->assertTrue(CalendarEvent::query()->where('event_key', $invite->event_key)->exists(), 'The same key as Google’s reading of the entry');
        $this->assertSame('2027-03-12 08:00:00', $invite->starts_at->format('Y-m-d H:i:s'));
        $this->assertSame($job->id, $invite->work_job_id);
        $this->assertSame($job->id, $this->email()->work_job_id);
    }

    // 36
    public function test_36_a_cancellation_changes_nothing_by_itself(): void
    {
        $g = FakeCalendar::install();
        $job = $this->entryOnJob($g);
        $entry = CalendarEvent::query()->where('event_key', CalendarEvent::keyFor(self::UID, null))->sole();
        $this->arrives($g, $this->ics('CANCEL', self::UID, "X-COPY:1\r\n"), 'Cancelled event: Acme Awards');

        $invite = CalendarInvite::query()->sole();
        $this->assertSame(['CANCEL', 'CANCELLED'], [$invite->method, $invite->status]);
        $this->assertNull($invite->work_job_id);
        $this->assertNull($this->email()->work_job_id, 'Not filed by itself');
        $this->assertSame('booked', $job->fresh()->status, 'The calendar is the source for cancellations');
        $this->assertTrue(CalendarEvent::query()->whereKey($entry->id)->exists());
        $this->assertSame(0, AuditEvent::query()->whereIn('action', ['job.cancelled', 'calendar.invite_linked'])->count());
    }

    // 37
    public function test_37_a_broken_invitation_file_stays_a_plain_document(): void
    {
        $g = FakeCalendar::install();
        $broken = "This isn't a calendar. Reply to sam.jones@crew.example.test\r\n";
        $m = $g->gmail->arrive(self::ORGANISER, 'Invitation: Acme Awards', ['files' => ['invite.ics' => $broken]]);
        $doc = app(GmailScanner::class)->store($m['id'], 'check', 'invite');

        $this->assertNotNull($doc);
        $this->assertSame(0, CalendarInvite::query()->count());
        $file = Document::query()->where('parent_id', $doc->id)->where('original_name', 'invite.ics')->sole();
        $this->assertNull($file->error);
        $this->assertNotSame('failed', $file->status);
        $this->assertStringNotContainsString('sam.jones@crew.example.test', (string) $file->text);
        $this->assertNotSame('failed', $doc->fresh()->status, 'No error shown');
        Queue::assertNotPushed(ReadDocument::class, fn (ReadDocument $job) => $job->documentId === $file->id);

        // One cut short mid-entry is the same.
        $cut = $g->gmail->arrive(self::ORGANISER, 'Invitation: Acme Awards (2)', ['files' => ['invite.ics' => "BEGIN:VCALENDAR\r\nBEGIN:VEVENT\r\nSUMMARY:Acme"]]);
        $this->assertNotNull(app(GmailScanner::class)->store($cut['id'], 'check', 'invite'));
        $this->assertSame(0, CalendarInvite::query()->count());
    }
}
