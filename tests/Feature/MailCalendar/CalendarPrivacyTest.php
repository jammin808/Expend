<?php

namespace Tests\Feature\MailCalendar;

use App\Domain\Ai\AiClient;
use App\Domain\Ai\AssistantTools;
use App\Domain\Calendar\Guests;
use App\Domain\Jobs\JobFinder;
use App\Domain\Text\Addresses;
use App\Models\CalendarEvent;
use App\Models\CalendarSource;
use App\Models\Client;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FakeAiClient;
use Tests\TestCase;

/**
 * Stage C tests 23–25: guests' addresses and domains never reach the AI or the assistant's answer. The domains only
 * pick the client; any address written in an entry's words is masked as "[email]" (Text\Addresses, the one masker).
 */
class CalendarPrivacyTest extends TestCase
{
    use RefreshDatabase;

    private FakeAiClient $ai;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Storage::fake('local');
        Setting::put('job_finder_auto', false);
        $this->ai = new FakeAiClient;
        $this->app->instance(AiClient::class, $this->ai);
    }

    public function test_23_the_job_finders_ai_request_has_no_address_and_no_domain(): void
    {
        Setting::put('anthropic_api_key', 'test-key');
        Client::query()->create(['name' => 'Acme Events Ltd', 'billing_email' => 'accounts@acme-events.example.test']);
        $this->entry('Maria @ Unit 3 with alex.smith@northwind.example.test', '2025-08-04 09:00:00', '2025-08-04 11:00:00',
            'Salford, ask for jo@harbour.example.test', ['organiser_domain' => 'acme-events.example.test', 'guest_domains' => ['acme-events.example.test', 'northwind.example.test']]);
        $this->ai->responses = [FakeAiClient::json(['entries' => [['i' => 0, 'work' => true, 'quote' => 'Unit 3', 'client' => null]]])];

        app(JobFinder::class)->run('2025-26');

        $this->assertCount(1, $this->ai->requests, 'The entry was asked about');
        $sent = json_encode($this->ai->requests[0]['messages'], JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('Unit 3', $sent);
        $this->assertStringContainsString('[email]', $sent);
        $this->assertStringNotContainsString('northwind', $sent);
        $this->assertStringNotContainsString('acme-events', $sent);
        $this->assertStringNotContainsString('alex.smith', $sent);
        $this->assertStringNotContainsString('harbour', $sent);
        $this->assertStringNotContainsString('example.test', $sent, 'No domain: not the guests’, the organiser’s or one in the words');
    }

    public function test_24_the_assistants_calendar_tool_gives_your_reply_the_client_and_from_gmail_never_domains_or_the_description(): void
    {
        $acme = Client::query()->create(['name' => 'Acme Events Ltd', 'billing_email' => 'accounts@acme-events.example.test']);
        $this->entry('Rig day, call alex.smith@acme-events.example.test', '2026-12-03 09:00:00', '2026-12-03 18:00:00', 'Hall 2',
            ['organiser_domain' => 'acme-events.example.test', 'guest_domains' => ['acme-events.example.test'], 'my_response' => 'tentative',
                'status' => 'tentative', 'description' => 'Door code 1234. Parking with the crew.']);
        $this->entry('Flight to Glasgow', '2026-12-04 07:00:00', '2026-12-04 08:15:00', null, ['event_type' => CalendarEvent::FROM_GMAIL, 'my_response' => 'accepted']);
        $this->entry('Dentist', '2026-12-05 09:00:00', '2026-12-05 09:30:00', null, ['my_response' => 'needsAction']);

        $out = app(AssistantTools::class)->run('calendar', ['date_from' => '2026-12-03', 'date_to' => '2026-12-05']);

        $rows = $out['calendar'];
        $this->assertCount(3, $rows);
        $this->assertSame('Rig day, call [email]', $rows[0]['what']);
        $this->assertSame('Hall 2', $rows[0]['where']);
        $this->assertSame('maybe', $rows[0]['your_reply']);
        $this->assertSame('tentative', $rows[0]['status']);
        $this->assertSame($acme->name, $rows[0]['client'], 'From the organiser’s domain');
        $this->assertArrayNotHasKey('from_gmail', $rows[0]);
        $this->assertTrue($rows[1]['from_gmail']);
        $this->assertSame('yes', $rows[1]['your_reply']);
        $this->assertSame('not yet', $rows[2]['your_reply']);
        $this->assertArrayNotHasKey('client', $rows[2]);
        $this->assertArrayNotHasKey('calendar', $rows[0], 'Only one calendar ticked: not named');
        $json = json_encode($out, JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('example.test', $json, 'No domains and no addresses');
        $this->assertStringNotContainsString('Door code', $json, 'No description');
        foreach ($rows as $row) {
            $this->assertEmpty(array_intersect(array_keys($row), ['description', 'organiser_domain', 'guest_domains', 'organiser', 'guests']));
        }

        // Two ticked calendars: each entry says which one it's in.
        $main = CalendarSource::query()->create(['kind' => 'api', 'google_calendar_id' => 'alex@example.test', 'name' => 'Your calendar', 'is_primary' => true, 'selected' => true]);
        $crew = CalendarSource::query()->create(['kind' => 'api', 'google_calendar_id' => 'crew1@group.calendar.google.com', 'name' => 'Crew rota', 'is_primary' => false, 'selected' => true]);
        CalendarEvent::query()->where('summary', 'Dentist')->update(['source_id' => $main->id]);
        CalendarEvent::query()->where('summary', 'like', 'Rig day%')->update(['source_id' => $crew->id]);
        $rows = app(AssistantTools::class)->run('calendar', ['date_from' => '2026-12-03', 'date_to' => '2026-12-05'])['calendar'];
        $this->assertSame('Crew rota', $rows[0]['calendar']);
        $this->assertSame('Your calendar', $rows[2]['calendar']);
    }

    public function test_25_guests_strip_is_the_one_masker_and_domains_leave_out_you_rooms_free_mail_and_your_own(): void
    {
        $text = 'Call <mailto:Alex.Smith@Acme-Events.example.test> or sam@crew.example.test about Hall 2.';
        $this->assertSame(Addresses::mask($text), Guests::strip($text));
        $this->assertSame('Call [email] or [email] about Hall 2.', Guests::strip($text));

        $guests = [
            ['email' => 'alex@example.test', 'self' => true],
            ['email' => 'hall2@resource.calendar.google.com', 'resource' => true],
            ['email' => 'crew1@group.calendar.google.com'],
            ['email' => 'alex.smith.example.test@gmail.com'],
            ['email' => 'ops@mydomain.example.test'],
            ['email' => 'Sam@Acme-Events.example.test'],
            ['email' => 'kim@acme-events.example.test'],
            ['email' => 'lee@crew.example.test'],
            ['displayName' => 'No address'],
        ];
        $this->assertSame(['acme-events.example.test', 'crew.example.test'], Guests::domains($guests, 'mydomain.example.test'));
        $this->assertSame([], Guests::domains([], null));
        $many = array_map(fn ($i) => ['email' => "a@d{$i}.example.test"], range(1, 30));
        $this->assertCount(Guests::MAX_DOMAINS, Guests::domains($many, null));
    }

    private function entry(string $summary, string $start, ?string $end, ?string $location, array $extra = []): CalendarEvent
    {
        return CalendarEvent::query()->create(['uid' => md5($summary.$start).'@cal', 'starts_at' => $start, 'ends_at' => $end, 'all_day' => false,
            'summary' => $summary, 'location' => $location] + $extra);
    }
}
