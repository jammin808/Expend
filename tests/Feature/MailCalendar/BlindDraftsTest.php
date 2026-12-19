<?php

namespace Tests\Feature\MailCalendar;

use App\Domain\Gmail\GmailChangeCheck;
use App\Domain\Gmail\GmailClient;
use App\Domain\Gmail\GmailHealth;
use App\Domain\Invoices\InvoiceEmails;
use App\Models\Setting;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\Feature\Invoices\InvoiceEmailFixtures;
use Tests\TestCase;

/**
 * The hourly Gmail check clears "Expend can't see your Gmail" only for what it can vouch for: reading Gmail. An invoice
 * left in Gmail drafts on a read-only connection can't be checked, so the invoice check's flag stays, the morning
 * nudges keep holding back "not sent", and the once-only message is sent once. Reading works, so it is worded as read
 * only with drafts it can't check, never as "can't see your Gmail" (second round, F1/F11).
 */
class BlindDraftsTest extends TestCase
{
    use InvoiceEmailFixtures;
    use RefreshDatabase;

    /** @var list<array> */
    private array $messages = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake(['api.telegram.org/*' => function (Request $r) {
            if (str_ends_with((string) parse_url($r->url(), PHP_URL_PATH), '/sendMessage')) {
                $this->messages[] = $r->data();
            }

            return Http::response(['ok' => true, 'result' => ['message_id' => count($this->messages) + 1]]);
        }]);
        Sleep::fake();
        $this->setUpInvoiceEmails();
        Setting::put('telegram_bot_token', '123:abc');
        Setting::put('telegram_chat_id', '42');
        Setting::put('telegram_buttons_on', true);
        Setting::put('google_client_id', 'abc.apps.googleusercontent.com');
        Setting::put('google_client_secret', 'secret');
        $this->at('2026-06-05 10:00');
    }

    private function at(string $london): void
    {
        $this->travelTo(CarbonImmutable::parse($london, 'Europe/London'));
    }

    /** @return list<array> the Telegram messages that say this */
    private function about(string $needle): array
    {
        return array_values(array_filter($this->messages, fn (array $m) => str_contains((string) ($m['text'] ?? ''), $needle)));
    }

    /** An invoice put in Gmail drafts and sent by hand from Gmail; then the connection becomes read-only. */
    private function readOnlyWithAnOpenDraft(): void
    {
        $emails = app(InvoiceEmails::class);
        $invoice = $emails->issueToGmail($this->draftInvoice($this->job('Gala dinner', po: false)), '2026-06-05')['invoice'];
        $this->gmail->sendByHand(InvoiceEmails::open($invoice)->gmail_draft_id);
        Setting::put('gmail_scopes', [GmailClient::READONLY]);
        Setting::put('gmail_history_id', (string) $this->gmail->historyId);

        $this->at('2026-06-06 08:23');
        $this->assertTrue($emails->checkAll()['blind'], 'The invoice check can’t check drafts');
        $this->assertTrue(InvoiceEmails::draftsUnchecked());
    }

    public function test_the_hourly_check_keeps_the_drafts_flag_and_the_nudges_never_say_not_sent(): void
    {
        $this->readOnlyWithAnOpenDraft();
        $since = InvoiceEmails::cantSee()['since'];

        $this->at('2026-06-06 09:11');
        $run = app(GmailChangeCheck::class)->run('hourly', 0);
        $this->assertSame('done', $run->status, (string) $run->error);
        $this->assertNotNull(InvoiceEmails::cantSee(), 'Reading Gmail worked, but the draft still can’t be checked');
        $this->assertSame($since, InvoiceEmails::cantSee()['since'], 'The same episode');
        // Reading Gmail works: read only, with drafts it can't check, not "can't see your Gmail".
        $state = GmailHealth::state();
        $this->assertSame(['scope', true], [$state['kind'], $state['drafts'] ?? false], 'Health doesn’t switch between kinds each hour');
        $words = GmailHealth::words($state);
        $this->assertSame('Gmail can only be read since 6 Jun', $words['title']);
        $this->assertSame('Expend reads your Gmail and still looks for POs, but it can’t check its drafts, so it can’t tell whether the invoice waiting there went. '
            .'Until it can, it won’t say it wasn’t sent. Press Reconnect Google and allow Expend to change your email: it only ever adds its own labels and drafts.', $words['detail']);

        $this->at('2026-06-06 09:13');
        $this->artisan('ledger:invoice-nudges')->assertSuccessful();
        $this->assertSame([], $this->about('is issued but not sent'), 'Never “not sent” about an invoice Expend can’t check');
        $this->assertSame([], $this->about('can’t see your Gmail'), 'It can see Gmail');
        $told = $this->about('can’t check its drafts');
        $this->assertCount(1, $told);
        $this->assertSame('Expend can read your Gmail but can’t check its drafts since 6 Jun, so it can’t tell whether the invoice waiting there went. '
            .'It still looks for POs. Until it can see the drafts, it won’t say the invoice wasn’t sent.', $told[0]['text']);

        // The Gmail card: no "can't see your Gmail" banner, the drafts line instead.
        $this->actingAs(User::factory()->create())->get('/settings/integrations')->assertInertia(fn ($page) => $page
            ->where('gmail.blind', null)
            ->where('gmail.drafts_unchecked', true));

        // The next hours: the same episode, and the message isn't sent again.
        $this->at('2026-06-06 09:23');
        app(InvoiceEmails::class)->checkAll();
        $this->at('2026-06-06 10:11');
        app(GmailChangeCheck::class)->run('hourly', 0);
        $this->assertSame($since, InvoiceEmails::cantSee()['since']);
        $this->assertTrue(InvoiceEmails::cantSee()['told']);
        $this->assertCount(1, $this->about('can’t check its drafts'));
    }

    public function test_gmail_turning_expend_away_on_a_read_only_connection_is_still_cant_see(): void
    {
        $this->readOnlyWithAnOpenDraft();
        InvoiceEmails::markBlind('Gmail said no (403)');

        $this->assertSame('blind', GmailHealth::state()['kind']);
        $this->assertStringStartsWith('Expend can’t see your Gmail since 6 Jun', (string) GmailHealth::message());
    }

    public function test_with_permission_to_write_drafts_again_the_check_clears_it(): void
    {
        $this->readOnlyWithAnOpenDraft();
        Setting::put('gmail_scopes', [GmailClient::SCOPE]);
        $this->assertFalse(InvoiceEmails::draftsUnchecked());

        $this->at('2026-06-06 09:11');
        app(GmailChangeCheck::class)->run('hourly', 0);

        $this->assertNull(InvoiceEmails::cantSee());
    }
}
