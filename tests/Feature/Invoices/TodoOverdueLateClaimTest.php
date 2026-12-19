<?php

namespace Tests\Feature\Invoices;

use App\Domain\Gmail\GmailClient;
use App\Domain\Invoices\ChaseLadder;
use App\Domain\Invoices\LateCharges;
use App\Domain\Telegram\Telegram;
use App\Domain\Todo\Fingerprints;
use App\Domain\Todo\TodoList;
use App\Models\Invoice;
use App\Models\Setting;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Stage T1 test 20: an overdue invoice with late-payment charges ticked says so on the to-do list ("Your next reminder
 * will also ask for…"), and nothing offers to send that reminder in one tap: on the mailer route the button is "Open the
 * invoice" (its page shows the words first), on Telegram too, as a link button. The reminder button's fingerprint moves
 * with the tick.
 */
class TodoOverdueLateClaimTest extends TestCase
{
    use InvoiceEmailFixtures;
    use LateChargeFixtures;
    use RefreshDatabase;

    private Invoice $invoice;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->setUpInvoiceEmails();
        // Without Gmail, Expend emails reminders itself.
        Setting::put('gmail_scopes', []);
        Setting::put('mail_method', 'server');
        $this->invoice = $this->lateInvoice(135000, '2026-10-03');
        $this->travelTo('2026-12-12 10:00:00');
    }

    /** The to-do item: its words, and each button as [code, label, link, style]. */
    private function todo(): array
    {
        $item = collect(TodoList::build(100)['items'])->firstWhere('key', 'invoice_overdue:'.$this->invoice->id);
        $this->assertNotNull($item);

        return [$item['detail'], array_map(fn (array $a) => [$a['code'], $a['label'], $a['href'] ?? null, $a['style']], $item['actions'])];
    }

    /** Telegram's invoice nudges at $london: each message's words and buttons. */
    private function nudges(string $london): array
    {
        $messages = [];
        Http::fake(['api.telegram.org/*' => function (Request $r) use (&$messages) {
            if (str_ends_with((string) parse_url($r->url(), PHP_URL_PATH), '/sendMessage')) {
                $messages[] = $r->data();
            }

            return Http::response(['ok' => true, 'result' => ['message_id' => count($messages) + 1]]);
        }]);
        Setting::put('telegram_bot_token', '123:abc');
        Setting::put('telegram_chat_id', '42');
        Setting::put('telegram_buttons_on', true);
        $this->travelTo(CarbonImmutable::parse($london, 'Europe/London'));
        $this->artisan('ledger:invoice-nudges')->assertSuccessful();

        return array_map(fn (array $m) => [$m['text'], collect($m['reply_markup']['inline_keyboard'] ?? [])->flatten(1)
            ->map(fn ($b) => [$b['text'], $b['callback_data'] ?? $b['url'] ?? null])->all()], $messages);
    }

    private function tick(bool $on): void
    {
        LateCharges::tick($this->invoice->fresh(), $on, (string) Fingerprints::of(LateCharges::CODE, (string) $this->invoice->id));
    }

    public function test_the_overdue_item_with_charges_ticked(): void
    {
        [$detail, $actions] = $this->todo();
        $this->assertStringNotContainsString('late-payment', $detail);
        $this->assertSame([['inv_chase', 'Send a reminder', null, 'default']], $actions);
        $before = Fingerprints::of('inv_chase', (string) $this->invoice->id);

        $this->tick(true);
        [$detail, $actions] = $this->todo();
        $this->assertStringEndsWith(' Your next reminder will also ask for late-payment charges (£87.38 today).', $detail);
        $this->assertSame([['link', 'Open the invoice', '/invoices/'.$this->invoice->id.'#remind', 'default']], $actions);
        $this->assertNotSame($before, Fingerprints::of('inv_chase', (string) $this->invoice->id), 'The reminder button is tied to whether it asks for charges');

        // Untick: as before, the same fingerprint as before the tick.
        $this->tick(false);
        $this->assertSame([['inv_chase', 'Send a reminder', null, 'default']], $this->todo()[1]);
        $this->assertSame($before, Fingerprints::of('inv_chase', (string) $this->invoice->id));
    }

    public function test_telegram_links_to_the_invoice_instead_of_sending(): void
    {
        $this->tick(true);
        $overdue = collect($this->nudges('2026-12-12 09:13'))->first(fn (array $m) => str_contains($m[0], 'overdue'));
        $this->assertNotNull($overdue);
        $this->assertSame('Invoice INV-0001 to Acme Events is 40 days overdue (£1,350.00). Your next reminder asks for late-payment charges: send it from the invoice’s page, where you can read it first.', $overdue[0]);
        $this->assertSame(['Open the invoice', url('/invoices/'.$this->invoice->id.'#remind')], $overdue[1][0]);
        $this->assertNotContains(Telegram::callbackData('inv_chase', (string) $this->invoice->id), array_column($overdue[1], 1));
        $this->assertStringNotContainsString('http', $overdue[0]);
    }

    public function test_with_gmail_a_drafted_reminder_with_charges_has_no_one_tap_send(): void
    {
        Setting::put('gmail_scopes', [GmailClient::SCOPE]);
        $this->tick(true);
        app(ChaseLadder::class)->make($this->invoice->fresh());
        $codes = array_column($this->todo()[1], 0);
        $this->assertNotContains('inv_chase_send', $codes);
    }
}
