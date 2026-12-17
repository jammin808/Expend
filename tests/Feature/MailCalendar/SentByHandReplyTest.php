<?php

namespace Tests\Feature\MailCalendar;

use App\Domain\Gmail\GmailChangeCheck;
use App\Domain\Invoices\InvoiceEmails;
use App\Models\GmailMessage;
use App\Models\InvoiceEmail;
use App\Models\MailEvent;
use App\Models\Setting;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\Feature\Invoices\InvoiceEmailFixtures;
use Tests\TestCase;

/**
 * Stage M, M9 (second round, F3): "I sent it myself" records when you pressed (or noon on the day you pick), not when
 * it went. A client's answer written between the real send and the press is still a reply about the invoice: for a
 * by-hand send, the invoice went out from the start of that day (or from when it was issued, when that was later the
 * same day). Mail written before it was issued is still never "a reply about" it.
 */
class SentByHandReplyTest extends TestCase
{
    use InvoiceEmailFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Sleep::fake();
        $this->setUpInvoiceEmails();
        Setting::put('po_found_seeded', true);
    }

    private function at(string $london): void
    {
        $this->travelTo(CarbonImmutable::parse($london, 'Europe/London'));
    }

    private function answer(string $thread, string $london, string $text): void
    {
        $this->gmail->arrive('Acme Accounts <accounts@acme.example.test>', 'Re: PO 4471 for Arena load-in', ['thread' => $thread, 'text' => $text,
            'at' => CarbonImmutable::parse($london, 'Europe/London')->timestamp]);
    }

    public function test_a_reply_written_before_you_pressed_i_sent_it_myself_is_still_a_reply(): void
    {
        $this->at('2026-06-05 07:00');
        $emails = app(InvoiceEmails::class);
        // The invoice goes into Gmail drafts at 07:00, in the PO's conversation.
        $invoice = $emails->issueToGmail($this->draftInvoice($this->job()), '2026-06-05')['invoice'];
        $thread = InvoiceEmails::open($invoice)->gmail_thread_id;
        $this->assertSame($this->po['thread'], $thread);
        Setting::put('gmail_history_id', (string) $this->gmail->historyId);

        // 06:30, before it was issued, the client wrote in that conversation; 08:00 you email it yourself from your phone;
        // 09:00 the client answers.
        $this->answer($thread, '2026-06-05 06:30', "Morning Alex, can you confirm the load-in time?\n\nAcme Accounts");
        $this->answer($thread, '2026-06-05 09:00', "Thanks Alex, got it. Can you add our PO number to the invoice?\n\nAcme Accounts");

        // 18:00 you tell Expend "I sent it myself" (today).
        $this->at('2026-06-05 18:00');
        $emails->markSentSelf($invoice->fresh());
        $this->assertSame('2026-06-05 17:00:00', $invoice->fresh()->sent_at->format('Y-m-d H:i:s'), 'Recorded at the press (UTC)');

        $this->at('2026-06-05 18:11');
        app(GmailChangeCheck::class)->run('hourly', 0);
        $this->assertSame(2, GmailMessage::query()->where('thread_id', $thread)->whereNotNull('document_id')->where('search', 'check')->count(), 'Both kept');

        $events = MailEvent::query()->get();
        $this->assertSame([['reply', $invoice->id]], $events->map(fn (MailEvent $e) => [$e->kind, $e->invoice_id])->all(),
            'The 09:00 answer is a reply about it; the 06:30 one was written before it was issued');
        $this->assertSame('2026-06-05 09:00', $events->first()->received_at->setTimezone('Europe/London')->format('Y-m-d H:i'), 'The 09:00 answer');
        $this->assertSame(['replaced', 'sent'], InvoiceEmail::query()->where('invoice_id', $invoice->id)->orderBy('id')->pluck('status')->all());
    }

    public function test_a_day_picked_in_the_past_counts_from_the_start_of_that_day(): void
    {
        $this->at('2026-06-03 10:00');
        $emails = app(InvoiceEmails::class);
        $invoice = $emails->issueToGmail($this->draftInvoice($this->job()), '2026-06-03')['invoice'];
        $thread = InvoiceEmails::open($invoice)->gmail_thread_id;
        Setting::put('gmail_history_id', (string) $this->gmail->historyId);
        $this->answer($thread, '2026-06-04 08:15', "Hi Alex, received, thanks. Payment run is Friday.\n\nAcme Accounts");

        // Two days later you say you sent it on 4 June.
        $this->at('2026-06-06 12:00');
        $emails->markSentSelf($invoice->fresh(), null, '2026-06-04');

        app(GmailChangeCheck::class)->run('hourly', 0);

        $this->assertSame([['reply', $invoice->id]], MailEvent::query()->get()->map(fn (MailEvent $e) => [$e->kind, $e->invoice_id])->all(), 'Written at 08:15 on the day it went');
    }
}
