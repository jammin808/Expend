<?php

namespace Tests\Feature\MailCalendar;

use App\Domain\Gmail\GmailChangeCheck;
use App\Domain\Gmail\NeedsYouLabel;
use App\Domain\Invoices\InvoiceEmails;
use App\Domain\Todo\TodoList;
use App\Events\GoogleAccountChanged;
use App\Models\Invoice;
use App\Models\MailCheck;
use App\Models\MailEvent;
use App\Models\Setting;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\Feature\Invoices\FakeGmail;
use Tests\Feature\Invoices\InvoiceEmailFixtures;
use Tests\TestCase;

/**
 * Stage M, third round: one invoice's week by Gmail, hour by hour, as the hourly check and the invoice check run it.
 * Put in your drafts on Monday and sent from Gmail by you; the client's one-line question on Tuesday is a reply to
 * answer; Wednesday's remittance keeps the amount the client wrote; on Thursday another Google account is connected
 * for a few hours and then the first again. All week Expend writes only its own drafts and label, the chat never holds
 * an email address, and every check finishes.
 */
class MailWeekTest extends TestCase
{
    use InvoiceEmailFixtures;
    use RefreshDatabase;

    private const OTHER = 'alex.other@example.test';

    /** @var list<array> what was sent to Telegram */
    private array $telegram = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake(['api.telegram.org/*' => function (Request $r) {
            $this->telegram[] = $r->data();

            return Http::response(['ok' => true, 'result' => ['message_id' => count($this->telegram)]]);
        }]);
        Sleep::fake();
        $this->at('2027-01-04 09:00'); // Monday
        $this->setUpInvoiceEmails();
        Setting::put('telegram_bot_token', '123:abc');
        Setting::put('telegram_chat_id', '42');
        Setting::put('telegram_buttons_on', true);
        Setting::put('po_found_seeded', true);
    }

    private function at(string $london): void
    {
        $this->travelTo(CarbonImmutable::parse($london, 'Europe/London'));
    }

    /** The hours until $london as the scheduler runs them: the Gmail check at :11, the invoice check at :23. */
    private function hoursUntil(string $london): void
    {
        $until = CarbonImmutable::parse($london, 'Europe/London');
        $hour = CarbonImmutable::now()->startOfHour();
        while ($hour->addMinutes(23)->lessThan($until)) {
            if ($hour->addMinutes(11)->greaterThanOrEqualTo(CarbonImmutable::now())) {
                $this->travelTo($hour->addMinutes(11));
                $check = app(GmailChangeCheck::class)->run('hourly', 0);
                $this->assertContains($check->status, ['done', 'partial'], $check->error ?? '');
                $this->travelTo($hour->addMinutes(23));
                app(InvoiceEmails::class)->checkAll();
            }
            $hour = $hour->addHour();
        }
        $this->travelTo($until);
    }

    /** @return array<string, array> the to-do list's items by key */
    private function items(): array
    {
        TodoList::forget();

        return collect(TodoList::build(100)['items'])->keyBy('key')->all();
    }

    private function switchTo(string $from, string $to): void
    {
        Setting::put('gmail_account', $to);
        GoogleAccountChanged::dispatch($from, $to);
    }

    public function test_one_invoices_week_by_gmail(): void
    {
        // Monday: issued into your Gmail drafts; you send it from Gmail after lunch.
        $invoice = app(InvoiceEmails::class)->issueToGmail($this->draftInvoice($this->job('Gala dinner', po: false)), '2027-01-04')['invoice'];
        $this->assertStringContainsString('it’s in your Gmail drafts', $this->items()['unsent:'.$invoice->id]['detail']);
        $this->hoursUntil('2027-01-04 14:05');
        $this->assertNull($invoice->fresh()->sent_at);
        $sent = $this->gmail->sendByHand(InvoiceEmails::open($invoice)->gmail_draft_id);
        $this->hoursUntil('2027-01-04 16:00');
        $this->assertNotNull($invoice->fresh()->sent_at, 'Sent from Gmail: recorded within the hour');
        $this->assertArrayNotHasKey('unsent:'.$invoice->id, $this->items());

        // Tuesday: a one-line question above the client's signature, in the invoice's conversation.
        $this->at('2027-01-05 10:40');
        $reply = $this->gmail->arrive('Acme Accounts <accounts@acme.example.test>', 'Re: Invoice INV-0001', ['thread' => $sent['threadId'],
            'text' => "Hi Alex, could you add our PO number?\n\nThanks,\nAcme Accounts\nRemittance advice is emailed once payment is made."])['id'];
        $this->hoursUntil('2027-01-05 12:00');
        $event = MailEvent::query()->where('kind', 'reply')->sole();
        $item = $this->items()[$event->todoKey()];
        $this->assertSame('https://mail.google.com/mail/u/'.FakeGmail::ACCOUNT.'/#all/'.$sent['threadId'], $item['actions'][0]['href']);
        $labelId = array_search(NeedsYouLabel::LABEL, $this->gmail->labels, true);
        $this->assertContains($labelId, $this->gmail->messages[$reply]['labels'], 'Expend/Needs you on the reply');

        // Wednesday: the remittance, with the invoice email quoted below it.
        $this->at('2027-01-06 15:10');
        $this->gmail->arrive('Acme Accounts <accounts@acme.example.test>', 'Remittance advice', ['text' => "Hi Alex,\n\nWe have paid INV-0001 today: £650.00.\n\nAcme Accounts\n\n"
            ."On Mon, 4 Jan 2027, Alex Smith wrote:\n> Invoice INV-0001 for £650.00 is attached.\n> Your account shows £1,950.00 owed in all."]);
        $this->hoursUntil('2027-01-06 17:00');
        $remit = MailEvent::query()->where('kind', 'remittance')->sole();
        $this->assertSame([$invoice->id, 65000], [$remit->invoice_id, $remit->amount_minor]);
        $this->assertSame('Remittance from Acme Events for £650: look for the payment', $this->items()[$remit->todoKey()]['title']);

        // Thursday: another Google account for the morning. Nothing of the first one's is labelled or linked there.
        $this->at('2027-01-07 09:30');
        [$first, $firstLabels] = [$this->gmail->messages, $this->gmail->labels];
        [$this->gmail->messages, $this->gmail->labels] = [[], []];
        $this->switchTo(FakeGmail::ACCOUNT, self::OTHER);
        $this->gmail->calls = [];
        $this->hoursUntil('2027-01-07 12:00');
        $this->assertSame([], array_values(array_filter($this->gmail->calls, fn (string $c) => str_contains($c, 'labels') || str_contains($c, 'batchModify'))));
        $item = $this->items()[$event->todoKey()];
        $this->assertStringContainsString('It’s in the Google account you connected before', $item['detail']);

        // The first account again in the afternoon: its emails are its own once more.
        [$this->gmail->messages, $this->gmail->labels] = [$first, $firstLabels];
        $this->switchTo(self::OTHER, FakeGmail::ACCOUNT);
        $this->hoursUntil('2027-01-07 16:00');
        $item = $this->items()[$event->todoKey()];
        $this->assertSame('https://mail.google.com/mail/u/'.FakeGmail::ACCOUNT.'/#all/'.$sent['threadId'], $item['actions'][0]['href']);

        // All week: only Expend's own drafts and label were written, never a send; the chat holds no address.
        $writes = array_filter($this->gmail->calls, fn (string $c) => ! str_starts_with($c, 'GET '));
        $this->assertSame([], array_values(array_filter($writes, fn (string $c) => preg_match('#^(POST|PUT|DELETE) (drafts|labels|messages/batchModify)\b#', $c) !== 1)));
        $this->assertSame([], array_values(array_filter($this->gmail->calls, fn (string $c) => str_contains($c, '/send'))));
        $this->assertStringNotContainsString('@', json_encode($this->telegram));
        $this->assertSame(0, MailCheck::query()->where('status', 'failed')->count());
        $this->assertSame(1, Invoice::query()->count());
    }
}
