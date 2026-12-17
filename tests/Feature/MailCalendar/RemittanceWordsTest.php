<?php

namespace Tests\Feature\MailCalendar;

use App\Domain\Gmail\GmailChangeCheck;
use App\Domain\Gmail\MailSieve;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\InvoiceEmail;
use App\Models\MailEvent;
use App\Models\Setting;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Invoices\FakeGmail;
use Tests\TestCase;

/**
 * Stage M, M9 (second round): what the sender wrote. "Thanks!" on a line of its own after the greeting doesn't end it, a
 * forwarded email inside the quoted history isn't the sender's own words, and "has been paid" about something other
 * than an invoice (a hotel room) isn't a remittance.
 */
class RemittanceWordsTest extends TestCase
{
    use RefreshDatabase;

    private FakeGmail $gmail;

    private Client $acme;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Sleep::fake();
        $this->travelTo(CarbonImmutable::parse('2027-03-12 10:05', 'Europe/London'));
        $this->gmail = FakeGmail::install();
        Setting::put('po_found_seeded', true);
        $this->acme = Client::query()->create(['name' => 'Acme Events', 'billing_email' => 'Acme Accounts <accounts@acme-events.example.test>']);
    }

    /** INV-0042 to Acme Events, sent 20 days ago into the Gmail conversation tINV. */
    private function invoice(): Invoice
    {
        $sentAt = CarbonImmutable::now()->subDays(20);
        $invoice = Invoice::query()->create(['status' => 'issued', 'number' => 'INV-0042', 'client_id' => $this->acme->id, 'currency' => 'GBP', 'total_minor' => 138000,
            'bill_to_name' => 'Acme Events', 'bill_to_email' => 'accounts@acme-events.example.test', 'issue_date' => $sentAt->toDateString(),
            'due_date' => $sentAt->addDays(30)->toDateString(), 'sent_at' => $sentAt, 'message_id' => 'inv-0042@alexsmith.example.test']);
        InvoiceEmail::query()->create(['invoice_id' => $invoice->id, 'kind' => 'invoice', 'route' => 'gmail', 'status' => 'sent', 'gmail_thread_id' => 'tINV',
            'rfc_message_id' => 'sent-inv-0042@mail.example.test', 'sent_at' => $sentAt]);
        Setting::put('gmail_history_id', (string) $this->gmail->historyId);

        return $invoice;
    }

    private function check(): void
    {
        app(GmailChangeCheck::class)->run('hourly', 0);
    }

    /**
     * Fourth round: "Hi, Alex," (a comma after the greeting) is a greeting too. Sixth round: so is one written in small
     * letters on a phone, and a name that is also a word ("Will"), when a comma (or nothing) ends it.
     */
    public static function greetings(): array
    {
        return ['Hi Alex,' => ['Hi Alex,'], 'Hi, Alex,' => ['Hi, Alex,'], 'hi alex,' => ['hi alex,'], 'hello sam' => ['hello sam'],
            'Hi Will,' => ['Hi Will,'], 'Dear Will,' => ['Dear Will,'], 'Hi Will Smith,' => ['Hi Will Smith,'], 'dear accounts team,' => ['dear accounts team,'],
            'Hiya Alex,' => ['Hiya Alex,']];
    }

    #[DataProvider('greetings')]
    public function test_a_thanks_line_after_the_greeting_doesnt_end_the_senders_words(string $greeting): void
    {
        $invoice = $this->invoice();
        $this->gmail->arrive('Acme Accounts <accounts@acme-events.example.test>', 'Invoice INV-0042', [
            'text' => $greeting."\n\nThanks!\n\nWe have paid INV-0042 today, £1,380.00 by BACS.\n\nAcme Accounts",
        ]);

        $this->check();

        $this->assertSame([['remittance', $invoice->id, 138000]], MailEvent::query()->get()->map(fn (MailEvent $e) => [$e->kind, $e->invoice_id, $e->amount_minor])->all());
    }

    /** Sixth round: in the invoice's own conversation the same small-letter email is a remittance, not "replied about". */
    public function test_a_small_letter_greeting_in_the_invoices_conversation_is_still_a_remittance(): void
    {
        $invoice = $this->invoice();
        $this->gmail->arrive('Acme Accounts <accounts@acme-events.example.test>', 'Re: Invoice INV-0042', [
            'thread' => 'tINV', 'text' => "hi alex,\n\nthanks!\n\nWe have paid this today, £1,380.00 by BACS.\n\nSam",
        ]);

        $this->check();

        $this->assertSame([['remittance', $invoice->id, 138000]], MailEvent::query()->get()->map(fn (MailEvent $e) => [$e->kind, $e->invoice_id, $e->amount_minor])->all());
    }

    /** Sixth round: a one-word answer after "Hello," is something said, not a name, so the signature below isn't theirs. */
    public static function oneWordAnswers(): array
    {
        return ['Hello, Sorted.' => ['Hello, Sorted.'], 'Hi, Attached.' => ['Hi, Attached.'], 'Hello, Approved!' => ['Hello, Approved!'], 'Hi Alex Noted' => ['Hi Alex Noted']];
    }

    #[DataProvider('oneWordAnswers')]
    public function test_a_one_word_answer_after_the_greeting_leaves_a_remittance_signature_out(string $line): void
    {
        $this->invoice();
        $this->gmail->arrive('Acme Accounts <accounts@acme-events.example.test>', 'Re: Arena load-in', [
            'text' => $line."\n\nKind regards\nSam\nAccounts Payable, Acme Events\nRemittance advice is emailed to suppliers once payment is made.",
        ]);

        $this->check();

        $this->assertSame([], MailEvent::query()->pluck('kind')->all(), 'A short answer with a signature isn’t a remittance');
    }

    public function test_a_forward_inside_the_quoted_email_is_not_the_senders_own_words(): void
    {
        $invoice = $this->invoice();
        $text = "Thanks Alex, we'll look into it on Monday.\n\nOn Thu, 11 Mar 2027 at 10:00, Alex Smith <alex@example.test> wrote:\n"
            ."> Hi Sam, your team sent me this but nothing has arrived yet:\n>\n> ---------- Forwarded message ---------\n"
            ."> From: Acme Accounts <accounts@acme-events.example.test>\n> Date: Mon, 1 Mar 2027\n> Subject: Remittance advice\n>\n> We have paid INV-0042.\n";
        $this->gmail->arrive('Acme Accounts <accounts@acme-events.example.test>', 'Re: INV-0042', ['thread' => 'tINV', 'text' => $text]);
        $this->check();

        $this->assertSame([['reply', $invoice->id]], MailEvent::query()->get()->map(fn (MailEvent $e) => [$e->kind, $e->invoice_id])->all(), 'A reply, not "look for the payment"');
    }

    /** Third round: "Hi Alex, <question>?" on one line, then Thanks and a signature that says "Remittance advice". */
    public function test_a_one_line_greeting_with_a_question_and_a_remittance_signature_is_a_reply(): void
    {
        $invoice = $this->invoice();
        $signature = "\n\nThanks\nSam\nAccounts, Acme Events\nRemittance advice is emailed once payment is made.\n";
        $this->gmail->arrive('Acme Accounts <accounts@acme-events.example.test>', 'Re: Invoice INV-0042', ['thread' => 'tINV',
            'text' => 'Hi Alex, can you add the PO number to this one please?'.$signature]);
        $this->gmail->arrive('Acme Accounts <accounts@acme-events.example.test>', 'Load-in on the 12th', [
            'text' => 'Hi Alex, are you free on the 12th for a load-in?'.$signature]);

        $this->check();

        $this->assertSame([['reply', $invoice->id]], MailEvent::query()->get()->map(fn (MailEvent $e) => [$e->kind, $e->invoice_id])->all(),
            'The question in the invoice’s conversation is a reply; the one outside it is nothing');
    }

    /** Third round: the amount (and number) come from what the sender wrote, not the invoice email quoted below it. */
    public function test_a_remittance_amount_is_read_from_the_senders_words_not_the_quoted_email(): void
    {
        $invoice = $this->invoice();
        $this->gmail->arrive('Acme Accounts <accounts@acme-events.example.test>', 'Payment', ['thread' => 'tINV',
            'text' => "Hello,\n\nWe have paid £1,380.00 for invoice INV-0042 today by BACS.\n\nKind regards\nJo Brown\nAccounts Payable | Acme Events\n\n"
                ."On Mon, 22 Feb 2027 at 10:05, Alex Smith <alex@example.test> wrote:\n> Please find attached invoice INV-0042 for £1,380.00.\n"
                ."> Our earlier balance was £1,200.00, see INV-0031.\n"]);

        $this->check();

        $this->assertSame([['remittance', $invoice->id, 138000]], MailEvent::query()->get()->map(fn (MailEvent $e) => [$e->kind, $e->invoice_id, $e->amount_minor])->all());
    }

    public function test_a_hotel_that_has_been_paid_is_not_a_remittance_but_an_invoice_that_has_been_paid_is(): void
    {
        $this->invoice();
        $this->gmail->arrive('Acme Producer <producer@acme-events.example.test>', 'Hotel for the Spring Gala', [
            'text' => "Hi Alex,\n\nYour room at the Premier Inn Harrogate has been paid for by us, £120.00, booking ref 55120.\n\nSam",
        ]);
        $this->check();
        $this->assertSame([], MailEvent::query()->where('kind', 'remittance')->pluck('amount_minor')->all());

        $this->assertFalse(MailSieve::remittance('Your room has been paid for by us.'));
        $this->assertTrue(MailSieve::remittance('Your invoice has been paid.'));
        $this->assertTrue(MailSieve::remittance('INV-0042 has been paid in full.'));
        $this->assertTrue(MailSieve::remittance('Please find attached our remittance advice.'));
        $this->assertFalse(MailSieve::remittance('The deposit has been paid, so the INVITE is confirmed.'), 'INVITE isn’t INV');
    }
}
