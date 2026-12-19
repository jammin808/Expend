<?php

namespace Tests\Feature\Invoices;

use App\Domain\Invoices\ChaseLadder;
use App\Domain\Invoices\InvoiceEmails;
use App\Domain\Invoices\LateCharges;
use App\Domain\Todo\Fingerprints;
use App\Jobs\PrepareInvoiceEmail;
use App\Models\Invoice;
use App\Models\InvoiceEmail;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Stage T1 test 16 (design 3.12): when Gmail fails while a reminder with charges is made, the existing words are kept;
 * a reminder waiting to be tried again keeps the figures frozen when it was asked for; a draft deleted in Gmail is made
 * again with today's figures; and two presses at once make one draft.
 */
class LateClaimFailuresTest extends TestCase
{
    use InvoiceEmailFixtures;
    use RefreshDatabase;

    private Invoice $invoice;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->setUpInvoiceEmails();
        $this->travelTo('2026-06-05 10:00:00');
        $this->client(['client_type' => 'business']);
        $emails = app(InvoiceEmails::class);
        $invoice = $emails->issueToGmail($this->draftInvoice(), '2026-06-05')['invoice'];
        $this->gmail->sendByHand(InvoiceEmails::open($invoice)->gmail_draft_id);
        $this->assertSame('sent', $emails->check(InvoiceEmails::open($invoice)));
        $this->invoice = $invoice->fresh();
        // 40 days overdue on 14 August 2026, the charges ticked: £8.36 interest and £40.00.
        $this->travelTo('2026-08-14 10:00:00');
        LateCharges::tick($this->invoice, true, (string) Fingerprints::of(LateCharges::CODE, (string) $this->invoice->id));
    }

    private function make(): array
    {
        return app(ChaseLadder::class)->make($this->invoice->fresh());
    }

    private function draftText(): ?string
    {
        $row = InvoiceEmails::open($this->invoice, 'reminder');

        return $row ? $this->gmail->draft($row->gmail_draft_id)['text'] : null;
    }

    public static function refusals(): array
    {
        return [
            'expired' => [401, null, 'The reminder for INV-0001 isn’t in your Gmail drafts: Gmail said: HTTP 401.'],
            'scope' => [403, 'insufficientPermissions', 'The reminder for INV-0001 isn’t in your Gmail drafts: Gmail said: Request had insufficient authentication scopes.'],
            'busy, no queue' => [429, null, 'The reminder for INV-0001 isn’t in your Gmail drafts: Gmail didn’t answer.'],
            'draft gone' => [404, null, 'The reminder for INV-0001 isn’t in your Gmail drafts: Gmail said: HTTP 404.'],
        ];
    }

    #[DataProvider('refusals')]
    public function test_gmail_refusals_keep_the_existing_words(int $status, ?string $reason, string $words): void
    {
        $this->gmail->failNext($status, 'drafts', 9, $reason);
        $made = $this->make();
        $this->assertSame($words, $made['message']);
        $this->assertSame('failed', $made['email']->status);
        $this->assertNull(InvoiceEmails::open($this->invoice, 'reminder'));
        $this->assertSame([], $this->gmail->drafts);

        // Gmail back the next day: a new reminder, with the next day's figures.
        (fn () => $this->failures = [])->call($this->gmail);
        $this->travelTo('2026-08-15 10:00:00');
        $again = $this->make()['email']->fresh();
        $this->assertSame(['drafted', '2026-08-15', 41], [$again->status, $again->late_to->format('Y-m-d'), (int) $again->late_from->diffInDays($again->late_to) + 1]);
    }

    public function test_without_permission_to_write_drafts_the_card_still_shows_and_the_tick_still_saves(): void
    {
        Setting::put('gmail_scopes', []);
        try {
            $this->make();
            $this->fail('A reminder was made without Gmail.');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('Press Reconnect Google and allow Expend to write drafts to make a reminder there, or send one from Expend.', $e->getMessage());
        }
        $this->assertSame(['ready', true], [LateCharges::for($this->invoice->fresh())['state'], LateCharges::for($this->invoice->fresh())['on']]);
        $this->assertSame('Taken off. Reminders won’t mention late-payment charges.',
            LateCharges::tick($this->invoice->fresh(), false, (string) Fingerprints::of(LateCharges::CODE, (string) $this->invoice->id)));
        $this->assertSame(0, InvoiceEmail::query()->where('kind', 'reminder')->count());
    }

    public function test_a_reminder_tried_again_after_gmail_was_busy_keeps_its_frozen_words(): void
    {
        Queue::fake();
        $this->gmail->down = true;
        $made = $this->make();
        $this->assertSame('Putting the reminder for INV-0001 in Gmail… Gmail didn’t answer, so Expend will try again in a minute.', $made['message']);
        $row = $made['email'];
        $this->assertSame(['pending', '11.75', 836, '2026-08-14'], [$row->status, $row->late_rate, $row->late_interest_minor, $row->late_to->format('Y-m-d')]);
        Queue::assertPushed(PrepareInvoiceEmail::class);

        // Tried again the next day: the same words, true when they were written.
        $this->travelTo('2026-08-15 10:00:00');
        $this->gmail->down = false;
        (new PrepareInvoiceEmail($this->invoice->id, 'reminder'))->handle(app(InvoiceEmails::class));
        $this->assertSame('drafted', $row->fresh()->status);
        $text = (string) $this->draftText();
        $this->assertStringContainsString('As this invoice is now 40 days overdue,', $text);
        $this->assertStringContainsString('interest of £8.36 up to 14 August 2026 (11.75% a year, simple; 20p a day until it’s paid)', $text);
        $this->assertSame('drafted', app(InvoiceEmails::class)->check($row->fresh()), 'It reads as Expend made it');
    }

    public function test_a_draft_deleted_in_gmail_is_made_again_with_todays_figures(): void
    {
        $first = $this->make()['email'];
        $this->gmail->deleteByHand($first->gmail_draft_id);
        $this->travelTo('2026-08-16 10:00:00');
        $second = $this->make()['email']->fresh();
        $this->assertNotSame($first->id, $second->id);
        $this->assertSame(['drafted', '2026-08-16', intdiv(65000 * 1175 * 42, 3650000)], [$second->status, $second->late_to->format('Y-m-d'), $second->late_interest_minor]);
        $this->assertStringContainsString('As this invoice is now 42 days overdue,', (string) $this->draftText());
    }

    public function test_two_presses_at_once_make_one_draft(): void
    {
        Queue::fake();
        // The first press is putting it in Gmail (its lock held): the second doesn't make another.
        $lock = Cache::lock('invoice-email:'.$this->invoice->id.':reminder', 60);
        $this->assertTrue($lock->get());
        $this->assertSame('pending', $this->make()['email']->status);
        $this->assertSame('pending', $this->make()['email']->status);
        $lock->release();
        $this->assertSame('drafted', $this->make()['email']->status);
        $this->assertCount(1, $this->gmail->drafts);
        $this->assertSame(1, InvoiceEmail::query()->where('kind', 'reminder')->count());
        $this->assertSame('11.75', InvoiceEmail::query()->where('kind', 'reminder')->sole()->late_rate);
    }
}
