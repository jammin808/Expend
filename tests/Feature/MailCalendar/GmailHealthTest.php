<?php

namespace Tests\Feature\MailCalendar;

use App\Domain\Gmail\GmailChangeCheck;
use App\Domain\Gmail\GmailClient;
use App\Domain\Gmail\GmailHealth;
use App\Domain\Intel\Cycle\CycleContext;
use App\Domain\Intel\Detectors\Health;
use App\Domain\Intel\Detectors\TodoGroupsDetector;
use App\Domain\Invoices\InvoiceEmails;
use App\Domain\Todo\TodoList;
use App\Models\MailCheck;
use App\Models\Setting;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\Feature\Invoices\FakeGmail;
use Tests\TestCase;

/**
 * Stage M, M7: whether Expend can see your Gmail. One Health finding (health:gmail) in the to-do list's health group,
 * in place of the old inline "Gmail needs reconnecting" item, and one Telegram message per episode, sent outside quiet
 * hours by whichever of the hourly check and the morning invoice nudges comes first.
 */
class GmailHealthTest extends TestCase
{
    use RefreshDatabase;

    private FakeGmail $gmail;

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
        $this->travelTo(CarbonImmutable::parse('2027-03-01 12:05', 'Europe/London'));
        $this->gmail = FakeGmail::install();
        Setting::put('google_client_id', 'abc.apps.googleusercontent.com');
        Setting::put('google_client_secret', 'secret');
        Setting::put('telegram_bot_token', '123:abc');
        Setting::put('telegram_chat_id', '42');
    }

    private function check(): ?MailCheck
    {
        return app(GmailChangeCheck::class)->run('hourly', 0);
    }

    /** Gmail's cursor at its point now, so a run reads only what arrives after. */
    private function startHere(): void
    {
        Setting::put('gmail_history_id', (string) $this->gmail->historyId);
    }

    /** @return array<string, array> the to-do list's items by key */
    private function items(): array
    {
        return collect(TodoList::build()['items'])->keyBy('key')->all();
    }

    /** @return list<array> the Telegram messages about not seeing Gmail */
    private function told(): array
    {
        return array_values(array_filter($this->telegram, fn (array $m) => str_contains((string) ($m['text'] ?? ''), 'can’t see your Gmail')));
    }

    // 34
    public function test_google_ending_the_connection_is_a_health_item_and_the_old_inline_item_is_gone(): void
    {
        $this->assertNull(GmailHealth::state());
        $this->assertArrayNotHasKey('health:gmail', $this->items());

        // Google ends the connection during the check.
        Setting::put('gmail_access_token', null);
        $this->gmail->revoked = true;
        $this->check();
        $this->travel(1)->days();

        $this->assertSame('ended', GmailHealth::state()['kind']);
        $items = $this->items();
        $item = $items['health:gmail'];
        $this->assertSame(['health', 'Gmail not connected since 1 Mar', '/settings/integrations#gmail', 'health.gmail'], [$item['group'], $item['title'], $item['href'], $item['code']]);
        $this->assertStringContainsString('Until you connect it again, Expend can’t look for POs, see replies to invoices or put drafts in Gmail.', $item['detail']);
        $this->assertStringEndsWith('Press Reconnect Google in Settings › Integrations.', $item['detail']);
        $this->assertTrue($item['snooze_only']);
        $this->assertArrayNotHasKey('gmail', $items, 'The old inline item is gone');
        $this->assertStringNotContainsString('@', $item['title'].$item['detail']);

        // The Health detector reports it; the to-do groups detector no longer does.
        $this->assertContains('health.gmail', (new Health)->codes());
        $this->assertSame(['health:gmail'], array_values(array_map(fn ($d) => $d->key, array_filter((new Health)->detect(new CycleContext), fn ($d) => $d->code === 'health.gmail'))));
        $groups = new TodoGroupsDetector;
        $this->assertNotContains('health.gmail', $groups->codes());
        $this->assertSame([], array_filter($groups->detect(new CycleContext), fn ($d) => $d->code === 'health.gmail'));
        $this->assertSame(['health.gmail', 'set:gmail_last_result'], [TodoGroupsDetector::classify('health:gmail')['code'], TodoGroupsDetector::classify('health:gmail')['subject_ref']]);

        // Disconnected by you (or never connected): nothing to say.
        GmailClient::disconnect();
        Setting::put('gmail_last_result', null);
        $this->assertNull(GmailHealth::state());
        $this->assertArrayNotHasKey('health:gmail', $this->items());
    }

    // 35
    public function test_read_only_a_check_that_stopped_and_gmail_turning_expend_away_each_say_so(): void
    {
        Setting::put('gmail_scopes', [GmailClient::READONLY]);
        $item = $this->items()['health:gmail'];
        $this->assertSame('Gmail can only be read', $item['title']);
        $this->assertSame('Expend can read your Gmail but can’t add its labels or write drafts there. Press Reconnect Google and allow Expend to change your email: it only ever adds its own labels and drafts.', $item['detail']);

        // A check that finished, then none for over 3 hours (the last one failed, with its reason).
        Setting::put('gmail_scopes', [GmailClient::SCOPE]);
        $this->startHere();
        $this->assertSame('done', $this->check()->status);
        $this->assertArrayNotHasKey('health:gmail', $this->items(), 'Just checked');
        $this->travel(3)->hours();
        $this->travel(5)->minutes();
        MailCheck::query()->create(['trigger' => 'hourly', 'status' => 'failed', 'started_at' => now()->subMinutes(30), 'finished_at' => now()->subMinutes(29), 'error' => 'Gmail was too busy to answer']);
        $item = $this->items()['health:gmail'];
        $this->assertSame('Gmail not checked since 1 Mar, 12:05', $item['title']);
        $this->assertSame('Expend looks at your Gmail every hour, and the last check didn’t finish: Gmail was too busy to answer. It tries again by itself; press Check now in Settings › Integrations to try at once.', $item['detail']);

        // Gmail turns Expend away: that comes first.
        InvoiceEmails::markBlind('Gmail said no (403)');
        $item = $this->items()['health:gmail'];
        $this->assertSame('Expend can’t see your Gmail since 1 Mar', $item['title']);
        $this->assertStringStartsWith('Gmail turned Expend away (', $item['detail']);
        $this->assertStringEndsWith('Until it can see it, Expend won’t look for POs or say an invoice wasn’t sent. Press Reconnect Google in Settings › Integrations.', $item['detail']);
    }

    // 36
    public function test_the_telegram_message_is_sent_once_by_the_check_outside_quiet_hours(): void
    {
        $this->startHere();

        // Quiet hours: the check is blind and says nothing.
        $this->travelTo(CarbonImmutable::parse('2027-03-01 22:30', 'Europe/London'));
        $this->gmail->failNext(403, 'history');
        $this->assertSame('blind', $this->check()->status);
        $this->assertSame([], $this->told());

        // The first check after 08:00 says it once, with a button to the Gmail card.
        $this->travelTo(CarbonImmutable::parse('2027-03-02 08:11', 'Europe/London'));
        $this->gmail->failNext(403, 'history');
        $this->assertSame('blind', $this->check()->status);
        $told = $this->told();
        $this->assertCount(1, $told);
        $this->assertSame('Expend can’t see your Gmail since 1 Mar (Gmail said: Request had insufficient authentication scopes), so it can’t look for POs or tell whether invoices went. Until it can, it won’t say they weren’t sent.', $told[0]['text']);
        $keyboard = $told[0]['reply_markup']['inline_keyboard'];
        $this->assertSame([['Reconnect Gmail', url('/settings/integrations#gmail')]], array_map(fn (array $b) => [$b['text'], $b['url'] ?? null], array_merge(...$keyboard)));
        $this->assertStringNotContainsString('@', $told[0]['text']);
        $this->assertTrue(InvoiceEmails::cantSee()['told']);

        // The morning invoice nudges don't say it again, nor does the next blind check.
        $this->travel(1)->hours();
        Artisan::call('ledger:invoice-nudges');
        $this->gmail->failNext(403, 'history');
        $this->check();
        $this->assertCount(1, $this->told());

        // A working check clears it; a new episode tells again.
        $this->travel(1)->hours();
        $this->assertSame('done', $this->check()->status);
        $this->assertNull(InvoiceEmails::cantSee());
        $this->travel(1)->hours();
        $this->gmail->failNext(403, 'history');
        $this->check();
        $this->assertCount(2, $this->told());
    }

    public function test_the_morning_nudges_say_it_when_no_check_has_since(): void
    {
        InvoiceEmails::markBlind('Google ended the connection');
        $this->travelTo(CarbonImmutable::parse('2027-03-02 09:13', 'Europe/London'));
        Artisan::call('ledger:invoice-nudges');
        $this->assertCount(1, $this->told());
        $this->assertTrue(InvoiceEmails::cantSee()['told']);
        $this->assertFalse(GmailHealth::tellOnce(), 'Once');
        $this->assertCount(1, $this->told());
    }

    // While Expend can't see Gmail but is still connected, the Gmail card says so, since when and why, with Connect
    // Gmail beside it (the button the health item and the Telegram message send you to press).
    public function test_the_gmail_card_says_it_cant_see_gmail_with_connect_gmail_beside_it(): void
    {
        $this->actingAs(User::factory()->create());
        $this->assertNull($this->get('/settings/integrations')->assertOk()->viewData('page')['props']['gmail']['blind']);

        InvoiceEmails::markBlind('Gmail said no (403).');
        $gmail = $this->get('/settings/integrations')->assertOk()->viewData('page')['props']['gmail'];
        $this->assertTrue($gmail['connected']);
        $this->assertSame(['since' => now()->toIso8601String(), 'why' => 'Gmail said no (403)'], $gmail['blind']);

        // Not connected: the card's own connect button and steps show instead (the health item says "not connected").
        Setting::put('gmail_refresh_token', null);
        $this->assertNull($this->get('/settings/integrations')->assertOk()->viewData('page')['props']['gmail']['blind']);

        $source = (string) file_get_contents(resource_path('js/pages/settings/integrations.tsx'));
        $this->assertMatchesRegularExpression('/\{gmail\.blind && \(.*?Expend can’t see your Gmail.*?router\.post\(\'\/settings\/gmail\/connect\'\)\}>\s*\{gmail\.button\}\s*<\/Button>/s', $source);
        $this->assertStringContainsString('(!gmail.connected || (!gmail.can_label && !gmail.blind))', $source, 'One connect button on the card at a time');
    }

    // The check line: "Checking now…" from the press until the check finishes; a check that didn't finish says so in red
    // with when it tries again; a check from another day says its day.
    public function test_the_check_line_says_checking_from_the_press_and_a_failed_check_in_red_with_its_day(): void
    {
        $source = (string) file_get_contents(resource_path('js/pages/settings/integrations.tsx'));
        $this->assertStringContainsString('const { words, bad } = gmailCheckWords(check.last, polling, check.reconnected_at);', $source, 'Queued counts as checking');
        $this->assertStringContainsString("if (checking) return { words: 'Checking now…', bad: false };", $source);
        $this->assertStringContainsString('didn’t finish${stopped ? \'\' : `: ${why(last.error)}`}. It tries again next hour.`, bad: true };', $source);
        $this->assertStringContainsString(': some emails wait for the next check.`, bad: true }', $source);
        $this->assertStringContainsString('const when = (iso: string) => (ukDay(new Date(iso)) === ukDay(new Date()) ? clock(iso) : dayClock(iso));', $source);
        $this->assertSame(0, preg_match_all('/`Last check \$\{clock\(/', $source), 'Every check line says its day when it wasn’t today');
        $this->assertStringContainsString("className={bad ? 'text-rose-700 dark:text-rose-400' : 'text-muted-foreground'}", $source);
        $this->assertSame(0, preg_match('/text-rose-600(?! dark:)/', $source), 'Red words readable in dark mode');
    }

    // 37
    public function test_an_old_finding_with_the_key_gmail_still_reads_as_gmail_health(): void
    {
        $this->assertSame('health.gmail', TodoGroupsDetector::classify('gmail')['code']);
        $this->assertSame('set:gmail_last_result', TodoGroupsDetector::classify('gmail')['subject_ref']);
    }
}
