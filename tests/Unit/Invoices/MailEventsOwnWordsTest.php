<?php

namespace Tests\Unit\Invoices;

use App\Domain\Gmail\MailSieve;
use App\Domain\Invoices\MailEvents;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Stage M, M9 (review fix): what the sender wrote this time, where remittance words count. The email it answers and the
 * signature are left out; a forwarded email's own words (and subject) count.
 */
class MailEventsOwnWordsTest extends TestCase
{
    private const HEAD = "From: Acme Accounts <accounts@acme-events.example.test>\nTo: alex@example.test\nDate: Tue, 9 Mar 2027 10:12:00 +0000\nSubject: Re: Invoice INV-0042\n\n";

    public function test_the_header_lines_and_a_signature_are_left_out(): void
    {
        $words = MailEvents::ownWords(self::HEAD."Hi Alex,\nWe can't pay this one until it shows our PO number.\n\nKind regards\nSam\nRemittance advice is emailed once payment is made.");

        $this->assertSame("Hi Alex,\nWe can't pay this one until it shows our PO number.\n\n", $words);
    }

    public function test_the_quoted_email_is_left_out(): void
    {
        $gmail = MailEvents::ownWords(self::HEAD."Thanks Alex, we will look at it.\n\nOn Mon, 22 Feb 2027 at 09:00, Alex Smith <\nalex@example.test> wrote:\n> Our remittance advice is attached.");
        $outlook = MailEvents::ownWords(self::HEAD."Thanks Alex, we will look at it.\n\nFrom: Alex Smith <alex@example.test>\nSent: 22 February 2027 09:00\nSubject: Remittance advice");
        $original = MailEvents::ownWords(self::HEAD."Noted.\n-----Original Message-----\nWe have paid it.");
        $quoted = MailEvents::ownWords(self::HEAD."Noted.\n> We have paid it.");
        $dashes = MailEvents::ownWords(self::HEAD."Noted.\n-- \nSam, Accounts. Remittance queries to accounts@acme-events.example.test");

        $this->assertSame("Thanks Alex, we will look at it.\n\n", $gmail);
        $this->assertSame("Thanks Alex, we will look at it.\n\n", $outlook);
        $this->assertSame("Noted.\n", $original);
        $this->assertSame("Noted.\n", $quoted);
        $this->assertSame("Noted.\n", $dashes);
    }

    public function test_a_sign_off_as_the_first_line_is_not_the_end(): void
    {
        $this->assertSame("Thanks!\nWe have paid INV-0042 today.", MailEvents::ownWords(self::HEAD."Thanks!\nWe have paid INV-0042 today."));
    }

    public function test_a_forwarded_email_counts_by_its_own_words_and_subject(): void
    {
        $text = "From: Alex Smith <alex@example.test>\nTo: ledger@expend.example.test\nDate: Wed, 10 Mar 2027\nSubject: Fwd: Payment\n\n"
            ."See below.\n\n---------- Forwarded message ---------\nFrom: Acme Events <accounts@acme-events.example.test>\nDate: Tue, 9 Mar 2027 at 10:12\n"
            ."Subject: Remittance advice\nTo: Alex Smith <alex@example.test>\n\nWe have paid INV-0042, £1,380.00, by BACS today.\n\nRegards\nAcme Accounts";

        $this->assertSame("Remittance advice\nWe have paid INV-0042, £1,380.00, by BACS today.\n\n", MailEvents::ownWords($text));
    }

    public function test_a_sign_off_after_a_greeting_alone_is_not_the_end_but_after_something_said_it_is(): void
    {
        $this->assertSame("Hi Alex,\n\nThanks!\n\nWe have paid INV-0042 today, £1,380.00 by BACS.\n\nAcme Accounts",
            MailEvents::ownWords(self::HEAD."Hi Alex,\n\nThanks!\n\nWe have paid INV-0042 today, £1,380.00 by BACS.\n\nAcme Accounts"));
        $this->assertSame("Good morning Alex,\n\nThank you\n\nPayment has been made for INV-0042.\n\n",
            MailEvents::ownWords(self::HEAD."Good morning Alex,\n\nThank you\n\nPayment has been made for INV-0042.\n\nKind regards,\nSam"));
        $this->assertSame("Hi Alex,\n\nThanks!\n\nWe have paid INV-0042 today.\n\n",
            MailEvents::ownWords(self::HEAD."Hi Alex,\n\nThanks!\n\nWe have paid INV-0042 today.\n\nThanks,\nSam\nRemittance team"));
        $this->assertSame("Can you resend the invoice?\n\n",
            MailEvents::ownWords(self::HEAD."Can you resend the invoice?\n\nThanks\nSam\nRemittance advice is sent on Fridays"));
    }

    /** Third round: a greeting with a question on the same line has said something, so the sign-off after it ends the words. */
    public function test_a_one_line_greeting_with_a_question_is_something_said(): void
    {
        $this->assertSame("Hi Alex, are you free on the 12th for a load-in?\n\n",
            MailEvents::ownWords(self::HEAD."Hi Alex, are you free on the 12th for a load-in?\n\nThanks\nSam\nAccounts, Acme Events\nRemittance advice is emailed once payment is made.\n"));
        $this->assertSame("Hello Sam, thanks for this. We will pay it on Friday.\n\n",
            MailEvents::ownWords(self::HEAD."Hello Sam, thanks for this. We will pay it on Friday.\n\nRegards\nAcme Accounts"));
        // A greeting with a name of up to three words is still only a greeting.
        $this->assertSame("Dear Sir or Madam,\n\nThank you\n\nWe have paid INV-0042.\n\n",
            MailEvents::ownWords(self::HEAD."Dear Sir or Madam,\n\nThank you\n\nWe have paid INV-0042.\n\nKind regards\nSam"));
        $this->assertSame("Good afternoon Alex Smith!\nThanks\nPaid today.\n",
            MailEvents::ownWords(self::HEAD."Good afternoon Alex Smith!\nThanks\nPaid today.\nThanks\nSam"));
    }

    public function test_a_forward_inside_the_quoted_email_is_not_the_senders_own_words(): void
    {
        $words = MailEvents::ownWords(self::HEAD."Thanks Alex, we'll look into it on Monday.\n\nOn Thu, 11 Mar 2027 at 10:00, Alex Smith <alex@example.test> wrote:\n"
            ."> Hi Sam, your team sent me this but nothing has arrived yet:\n>\n> ---------- Forwarded message ---------\n"
            ."> From: Acme Accounts <accounts@acme-events.example.test>\n> Date: Mon, 1 Mar 2027\n> Subject: Remittance advice\n>\n> We have paid INV-0042.\n");

        $this->assertSame("Thanks Alex, we'll look into it on Monday.\n\n", $words);
    }

    public function test_a_forward_below_a_signature_still_counts(): void
    {
        $words = MailEvents::ownWords(self::HEAD."FYI\n-- \nAlex\n\n---------- Forwarded message ---------\nFrom: Acme Accounts <accounts@acme-events.example.test>\n"
            ."Subject: Remittance advice\n\nWe have paid INV-0042.\n");

        $this->assertSame("Remittance advice\nWe have paid INV-0042.\n", $words);
    }

    /** Fourth round: greetings written with a comma after the greeting word, names joined by & or /, an emoji, a no-break space or a dash. */
    public static function greetings(): array
    {
        return [
            'comma after Hi' => ['Hi, Alex,'],
            'comma after Hello' => ['Hello, Alex!'],
            'comma after Good morning' => ['Good morning, Alex,'],
            'Hi there, name' => ['Hi there, Alex,'],
            'Hi there' => ['Hi there,'],
            'ampersand' => ['Hi Alex & Sam,'],
            'Sir/Madam' => ['Dear Sir/Madam,'],
            'emoji' => ['Hi Alex 👋'],
            'emoji with a skin tone' => ['Hi Alex 👋🏽!'],
            'no-break space' => ["Hi Alex,\u{00A0}"],
            'no-break space inside' => ["Hi\u{00A0}Alex,"],
            'en dash' => ['Hi Alex –'],
            'plain' => ['Hi Alex,'],
            'Morning all' => ['Morning all,'],
            'apostrophe and hyphen' => ['Dear Mr O’Brien-Smith,'],
            'capitals' => ['HI ALEX,'],
            'no name' => ['Hello'],
            // Fifth round: names start with a capital; initials and short titles keep their full stop.
            'Sir or Madam' => ['Dear Sir or Madam,'],
            'and between names' => ['Hi Alex and Sam,'],
            'Hi all' => ['Hi all,'],
            'Good morning team' => ['Good morning team!'],
            'title with a stop' => ['Dear Mrs. Smith,'],
            'initials' => ['Hi A.J.,'],
            // Sixth round: small letters (written on a phone) when a comma or nothing ends it, and a name that is also a
            // word ("Will") when it has its capital and a comma.
            'small letters' => ['hi alex,'],
            'a small-letter name' => ['Hi alex,'],
            'small letters, nothing after' => ['hello sam'],
            'small letters, a team' => ['dear accounts team,'],
            'Will' => ['Hi Will,'],
            'Dear Will' => ['Dear Will,'],
            'Will and a surname' => ['Hi Will Smith,'],
            'Hiya' => ['Hiya Alex,'],
        ];
    }

    #[DataProvider('greetings')]
    public function test_a_thanks_line_after_any_greeting_is_not_the_end(string $greeting): void
    {
        $words = MailEvents::ownWords(self::HEAD.$greeting."\n\nThanks!\n\nWe have paid INV-0042 today, £1,380.00 by BACS.\n\nKind regards\nSam");

        $this->assertSame($greeting."\n\nThanks!\n\nWe have paid INV-0042 today, £1,380.00 by BACS.\n\n", $words);
    }

    /** Fourth round: a comma between words, a question or a sentence after the name is something said. */
    public static function saidLines(): array
    {
        return [
            'thanks after the name' => ['Hello Sam, thanks.'],
            'a short sentence' => ['Hi Alex, all paid.'],
            'a question' => ['Hi, Alex, can you resend it?'],
            'four words' => ['Hi Alex we paid today'],
            // Fifth round: a short reply after the greeting is something said, so the signature isn't theirs.
            'received with thanks' => ['Hello, received with thanks.'],
            'got it' => ['Hi Alex got it.'],
            'noted after a full stop' => ['Morning Alex. Noted.'],
            'will do' => ['Hi Alex will do.'],
            'all received' => ['Hello, all received.'],
            'a capital word that is not a name' => ['Hi Alex Noted'],
            'any update' => ['Hey Alex any update?'],
            // Sixth round: a one-word answer after the greeting, with its capital ("Hello, Sorted.").
            'sorted' => ['Hello, Sorted.'],
            'attached' => ['Hi, Attached.'],
            'approved' => ['Hello, Approved!'],
            'small letters and a full stop' => ['hi alex got it.'],
        ];
    }

    #[DataProvider('saidLines')]
    public function test_a_greeting_line_that_goes_on_has_said_something(string $line): void
    {
        $this->assertSame($line."\n\n", MailEvents::ownWords(self::HEAD.$line."\n\nRegards\nAcme Accounts\nRemittance advice is emailed once payment is made."));
    }

    /** Fifth round: a short acknowledgement with a remittance line in its signature is a reply, not a remittance. */
    public function test_a_short_thank_you_is_not_made_a_remittance_by_its_signature(): void
    {
        $own = MailEvents::ownWords(self::HEAD."Hello, received with thanks.\n\nKind regards\nSam Jones\nAccounts Payable, Acme Events\nRemittance advice is emailed on the day of payment.\n");

        $this->assertSame("Hello, received with thanks.\n\n", $own);
        $this->assertFalse(MailSieve::remittance("Re: Invoice INV-0042\n".$own));
        $this->assertTrue(MailSieve::remittance(MailEvents::ownWords(self::HEAD."Hi Alex, we have paid INV-0042 today.\nThanks\nSam\n")));
    }
}
