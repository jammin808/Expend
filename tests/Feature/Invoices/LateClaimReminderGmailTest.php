<?php

namespace Tests\Feature\Invoices;

use App\Domain\Invoices\ChaseLadder;
use App\Domain\Invoices\InvoiceEmails;
use App\Domain\Invoices\LateCharges;
use App\Domain\Todo\Fingerprints;
use App\Models\Invoice;
use App\Models\InvoiceEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * Stage T1 test 14: a ticked claim goes into the next Gmail reminder as one paragraph, frozen on the reminder's row,
 * so the draft still reads as Expend made it the next day; unticking it makes the next reminder without it; a draft
 * you edited is never replaced; and a reminder that asks for charges is never sent in one tap.
 */
class LateClaimReminderGmailTest extends TestCase
{
    use InvoiceEmailFixtures;
    use RefreshDatabase;

    /** £650.00 due 5 July 2026, 40 days overdue on 14 August: 11.75% (Bank Rate 3.75% on 30 June 2026). */
    private const PARAGRAPH = 'As this invoice is now 40 days overdue, I’m claiming statutory interest and compensation under the Late Payment of Commercial Debts (Interest) Act 1998:'
        .' interest of £8.36 up to 14 August 2026 (11.75% a year, simple; 20p a day until it’s paid), and a fixed sum of £40.00. That’s £48.36 on top of the £650.00 still due.';

    private const STAGE_3 = "Hello,\n\nInvoice INV-0001 for Arena load-in, 3–4 Jun 2026 (PO 4471), for £650.00, was due on 5 July 2026 and is now over a month overdue. The invoice is attached again.\n\n"
        ."Please could you pay it this week, or let me know if there’s a problem with it?\n\n".self::PARAGRAPH."\n\nIf you’ve already paid, thank you, and please ignore this.\n\n"
        ."My bank details are on the invoice.\n\nMany thanks,\nAlex Smith Sound\n";

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->setUpInvoiceEmails();
        $this->travelTo('2026-06-05 10:00:00');
        $this->client(['client_type' => 'business']);
    }

    /** Issued on 5 June (due 5 July), put in Gmail and sent from there the same day. */
    private function sentInvoice(): Invoice
    {
        $emails = app(InvoiceEmails::class);
        $invoice = $emails->issueToGmail($this->draftInvoice(), '2026-06-05')['invoice'];
        $this->gmail->sendByHand(InvoiceEmails::open($invoice)->gmail_draft_id);
        $this->assertSame('sent', $emails->check(InvoiceEmails::open($invoice)));

        return $invoice->fresh();
    }

    private function tick(Invoice $invoice, bool $on): string
    {
        return LateCharges::tick($invoice->fresh(), $on, (string) Fingerprints::of(LateCharges::CODE, (string) $invoice->id));
    }

    private function make(Invoice $invoice): array
    {
        return app(ChaseLadder::class)->make($invoice->fresh());
    }

    private function draftText(Invoice $invoice): ?string
    {
        $row = InvoiceEmails::open($invoice, 'reminder');

        return $row ? $this->gmail->draft($row->gmail_draft_id)['text'] : null;
    }

    public function test_a_ticked_claim_is_frozen_in_the_reminder_and_untick_replaces_it(): void
    {
        $invoice = $this->sentInvoice();
        $this->travelTo('2026-08-14 10:00:00');
        $inv = $this->make($invoice);
        $plain = $inv['email'];
        $this->assertNull($plain->late_rate, 'Not ticked: no charges');
        $this->assertStringNotContainsString('statutory interest', (string) $this->draftText($invoice));

        $this->assertSame('Added. Your next reminder will ask for £48.36 in late-payment charges.', $this->tick($invoice, true));
        // The draft already made is left as it is (a tick touches no draft); the next "Make a reminder" replaces it.
        $this->assertStringNotContainsString('statutory interest', (string) $this->draftText($invoice));
        $made = $this->make($invoice);
        $this->assertSame('A reminder for INV-0001 (40 days overdue) is in your Gmail drafts, ready to send. It asks for £48.36 in late-payment charges.', $made['message']);
        $this->assertSame('replaced', $plain->fresh()->status);
        $row = $made['email']->fresh();
        $this->assertSame([65000, 836, 20, 4000, '11.75', '2026-07-06', '2026-08-14'],
            [$row->late_owed_minor, $row->late_interest_minor, $row->late_daily_minor, $row->late_fixed_minor, $row->late_rate, $row->late_from->format('Y-m-d'), $row->late_to->format('Y-m-d')]);
        $this->assertSame(trim(self::STAGE_3), trim((string) $this->draftText($invoice)));
        $this->assertSame(self::STAGE_3, ChaseLadder::text($invoice->fresh(), 3, null, LateCharges::fromRow($row)));

        // Never in one tap: you read it in Gmail before it goes.
        $this->assertSame('It asks for late-payment charges: read it in Gmail before it goes.', app(InvoiceEmails::class)->oneTapProblem($invoice->fresh(), 'reminder', live: false));

        // The next day: another day's interest, but the draft still reads exactly as Expend made it (its words come
        // from the row), so it isn't taken for yours, and "Make a reminder" keeps it.
        $this->travelTo('2026-08-15 10:00:00');
        $this->assertSame('drafted', app(InvoiceEmails::class)->check($row->fresh()));
        $this->assertSame($row->draft_message_id, $row->fresh()->current_message_id ?? $row->draft_message_id);
        $this->assertSame('The reminder for INV-0001 is already in your Gmail drafts, ready to send.', $this->make($invoice)['message']);
        $this->assertSame(trim(self::STAGE_3), trim((string) $this->draftText($invoice)));
        $this->assertSame(1, InvoiceEmail::query()->where('kind', 'reminder')->where('status', 'drafted')->count());

        // Untick: the next reminder replaces Expend's unedited draft with one without the paragraph.
        $this->assertSame('Taken off. Reminders won’t mention late-payment charges.', $this->tick($invoice, false));
        $again = $this->make($invoice);
        $this->assertSame('replaced', $row->fresh()->status);
        $this->assertNull($again['email']->fresh()->late_rate);
        $this->assertStringNotContainsString('statutory interest', (string) $this->draftText($invoice));
        $this->assertNull(app(InvoiceEmails::class)->oneTapProblem($invoice->fresh(), 'reminder', live: false));
    }

    public function test_a_draft_you_edited_is_never_replaced(): void
    {
        $invoice = $this->sentInvoice();
        $this->travelTo('2026-08-14 10:00:00');
        $this->tick($invoice, true);
        $row = $this->make($invoice)['email'];
        $this->gmail->edit($row->gmail_draft_id, [], "Hello,\n\nMy own words about INV-0001.\n");

        $this->tick($invoice, false);
        try {
            $this->make($invoice);
            $this->fail('An edited reminder was replaced.');
        } catch (InvalidArgumentException $e) {
            // It says that the charges Expend wrote into it won't go now (unticked), and how to write it again.
            $this->assertSame('Your edited reminder for INV-0001 is still in your Gmail drafts, and Expend wrote late-payment charges into it that won’t go in a reminder now: check it there before you send it, or delete it there and make a reminder again.', $e->getMessage());
        }
        $this->assertSame("Hello,\n\nMy own words about INV-0001.", trim((string) $this->draftText($invoice)));
    }
}
