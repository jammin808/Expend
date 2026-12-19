<?php

namespace Tests\Feature\MailCalendar;

use App\Domain\Gmail\GmailClient;
use App\Domain\Intel\Cycle\CycleContext;
use App\Domain\Intel\Cycle\CycleRunner;
use App\Domain\Intel\Cycle\MorningReport;
use App\Domain\Intel\Cycle\Steps\RecommendAlerts;
use App\Domain\Intel\ToDoOnly;
use App\Domain\Telegram\Telegram;
use App\Domain\Todo\TodoList;
use App\Models\CalendarSource;
use App\Models\Document;
use App\Models\Finding;
use App\Models\Setting;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Stage M, shared helper Intel\ToDoOnly (part of test 48a): invoice replies and remittances are never sent as a
 * Telegram alert, however much money they carry; a code or group on the to-do-only lists (Stage C's calendar items;
 * here put there by test-only config) is left out of the alerts, the morning report's Telegram message and /todo, and
 * stays on the to-do list.
 */
class ToDoOnlyTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::put('job_finder_auto', false);
        Setting::put('intel_cycle', 'on');
        Setting::put('telegram_bot_token', '123:abc');
        Setting::put('telegram_chat_id', '42');
        Setting::put('telegram_buttons_on', true);
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => []])]);
        $utc = CarbonImmutable::parse('2026-11-24 07:31:00', 'Europe/London')->utc();
        Carbon::setTestNow($utc);
        CarbonImmutable::setTestNow($utc);
        $this->actingAs(User::factory()->create(['name' => 'Alex Smith']));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function finding(array $fields): Finding
    {
        $n = ++$this->n;

        return Finding::unguarded(fn () => Finding::query()->create($fields + ['key' => 'test:'.$n, 'group' => 'revenue', 'severity' => 'critical', 'first_seen_at' => now(),
            'last_seen_at' => now(), 'state' => 'open', 'reopened' => 0, 'currency' => 'GBP']));
    }

    /** @return list<string> the texts sent to Telegram */
    private function sent(): array
    {
        return Http::recorded(fn (Request $r) => str_contains($r->url(), '/sendMessage'))->map(fn ($pair) => (string) $pair[0]['text'])->values()->all();
    }

    private function alerts(): array
    {
        return (new RecommendAlerts)->run(new CycleContext(runId: 1, deadline: now()->addMinute()))->counts;
    }

    public function test_invoice_replies_and_remittances_are_never_alerted(): void
    {
        $this->assertSame(['invoice.reply', 'invoice.remittance'], ToDoOnly::NOT_ALERTED);
        // Stage C: the calendar's items are to-do only (design C §10), and so are its two calendar health items; stage T:
        // so is the Bank Rate health item (no new Telegram message).
        $this->assertSame(['calendar.job_changed', 'calendar.po_entry', 'calendar.file_unshared', 'health.own_calendar', 'health.calendar_access', 'health.bank_rate'], ToDoOnly::CODES);
        $this->assertSame(['calendar'], ToDoOnly::GROUPS);
        $this->finding(['code' => 'invoice.remittance', 'group' => 'invoice', 'title' => 'Remittance from Acme Events for £1,380: look for the payment',
            'amount_pence' => 138000, 'direction' => 'owed_to_you']);
        $this->finding(['code' => 'invoice.reply', 'group' => 'invoice', 'title' => 'Acme Events replied about INV-0042', 'amount_pence' => 138000, 'direction' => 'owed_to_you']);
        $this->finding(['code' => 'tx.duplicate', 'group' => 'duplicates', 'title' => 'Charged twice by Stage hire Ltd', 'amount_pence' => -90000, 'direction' => 'at_risk']);

        $this->assertSame(1, $this->alerts()['sent']);

        $this->assertSame(['⚠ Charged twice by Stage hire Ltd (£900.00)'], array_map(fn ($t) => strtok($t, "\n"), $this->sent()));
    }

    public function test_a_to_do_only_code_never_reaches_telegram_but_stays_on_the_list(): void
    {
        config(['intel.todo_only_codes' => ['tx.duplicate']]);
        $this->finding(['code' => 'tx.duplicate', 'group' => 'duplicates', 'title' => 'Charged twice by Stage hire Ltd', 'amount_pence' => -90000, 'direction' => 'at_risk']);
        $this->finding(['code' => 'tax.deadline', 'group' => 'deadline', 'title' => 'Tax return 2025-26 due in 5 days', 'due_on' => '2026-11-29']);
        $this->assertContains('tx.duplicate', ToDoOnly::notAlerted());

        // Alerts.
        $this->assertSame(1, $this->alerts()['sent']);
        $this->assertSame(['⚠ Tax return 2025-26 due in 5 days'], array_map(fn ($t) => strtok($t, "\n"), $this->sent()));

        // The morning report: on its page, not in its message.
        $report = MorningReport::build(app(CycleRunner::class)->start('morning'));
        $this->assertContains('Charged twice by Stage hire Ltd', array_column($report['found']['items'], 'title'), 'The overnight report page lists it');
        $text = MorningReport::telegram($report);
        $this->assertStringNotContainsString('Stage hire', $text);
        $this->assertStringNotContainsString('May be lost', $text, 'Its money isn’t counted in the message either');
        $this->assertStringContainsString('Tax return 2025-26', $text);
    }

    public function test_a_to_do_only_code_or_group_is_left_out_of_the_todo_message(): void
    {
        $doc = Document::query()->create(['source' => 'email', 'original_name' => 'call-sheet.pdf', 'stored_path' => 'x', 'sha256' => str_repeat('c', 64),
            'status' => 'held', 'email_subject' => 'Call sheet', 'email_from' => 'Acme Events']);
        $item = collect(TodoList::build(100)['items'])->firstWhere('key', 'doc:'.$doc->id);
        $this->assertSame(['doc.held', 'documents'], [$item['code'] ?? null, $item['group']]);

        Telegram::sendTodo('42');
        $this->assertNotEmpty(array_filter($this->sent(), fn ($t) => str_contains($t, 'Held: Call sheet')), 'Sent while not on the lists');

        foreach ([['intel.todo_only_codes' => ['doc.held']], ['intel.todo_only_groups' => ['documents']]] as $config) {
            Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => []])]);
            config($config + ['intel.todo_only_codes' => [], 'intel.todo_only_groups' => []]);

            Telegram::sendTodo('42');

            $this->assertSame(['Nothing needs you this week. 👍'], $this->sent(), json_encode($config));
            $this->assertNotNull(collect(TodoList::build(100)['items'])->firstWhere('key', 'doc:'.$doc->id), 'Still on the to-do list');
        }
    }

    /**
     * Stage C's calendar health items stay on the to-do list: Expend's own calendar failing for three hours, and the
     * calendar and Drive permissions still missing 14 days after the calendar was first read, never reach /todo or the
     * Monday digest, nor the morning report's message (design C §17: nothing new about the calendar on Telegram).
     */
    public function test_stage_c_calendar_health_items_never_reach_telegram(): void
    {
        Http::preventStrayRequests();
        Setting::put('own_calendar_on', true);
        Setting::put('own_calendar_result', ['ok' => false, 'at' => now()->toIso8601String(), 'failing_since' => now()->subHours(3)->toIso8601String(),
            'message' => 'Google said Expend’s calendar is gone. Switch it on again in Settings › Integrations › Calendar.']);
        FakeCalendar::install([GmailClient::SCOPE]);
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => []])]);
        Setting::put('calendar_ics_url', 'https://calendar.example.test/private/basic.ics');
        Setting::put('calendar_synced_at', now()->format('Y-m-d H:i'));
        CalendarSource::feed();
        DB::table('calendar_sources')->update(['created_at' => now()->subDays(15)]);

        $keys = array_column(TodoList::build(100)['items'], 'key');
        $this->assertContains('health:own_calendar', $keys, 'On the to-do list');
        $this->assertContains('health:calendar_access', $keys, 'On the to-do list');

        Telegram::sendTodo('42');
        $this->assertSame(['Nothing needs you this week. 👍'], $this->sent());

        $text = MorningReport::telegram(MorningReport::build(app(CycleRunner::class)->start('morning')));
        $this->assertStringNotContainsString('Expend’s calendar in Google', $text);
        $this->assertStringNotContainsString('open files attached to calendar entries', $text);
    }
}
