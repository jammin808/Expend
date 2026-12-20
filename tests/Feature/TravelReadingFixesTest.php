<?php

namespace Tests\Feature;

use App\Domain\Ai\AiClient;
use App\Domain\Ai\AiRefusal;
use App\Domain\Ai\AiResult;
use App\Domain\Ai\AnthropicAiClient;
use App\Domain\Documents\AiConfig;
use App\Domain\Documents\DocumentIntake;
use App\Domain\Gmail\GmailScanner;
use App\Domain\Todo\TodoList;
use App\Domain\Travel\TravelReader;
use App\Domain\Verification\Verifier;
use App\Jobs\ReadTravelEmail;
use App\Models\GmailMessage;
use App\Models\Setting;
use App\Models\TravelItem;
use App\Models\User;
use GuzzleHttp\Client as Guzzle;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeAiClient;
use Tests\TestCase;

/** Dec 2026: travel emails read with the cheaper model, declined promos, one-press re-read, personal trips' payments. */
class TravelReadingFixesTest extends TestCase
{
    use RefreshDatabase;

    private FakeAiClient $ai;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ai = new FakeAiClient;
        $this->app->instance(AiClient::class, $this->ai);
        Setting::put('anthropic_api_key', 'sk-ant-test');
        Setting::put('ai_extraction', 'on_demand');
        Setting::put('ai_model', 'claude-opus-5-5');
    }

    private function uberEmail(): GmailMessage
    {
        $raw = "From: Uber Receipts <noreply@uber.example.test>\r\nSubject: Your Thursday evening trip with Uber\r\nDate: Thu, 13 Mar 2025 23:40:00 +0000\r\nContent-Type: text/plain; charset=utf-8\r\n\r\n"
            ."Thanks for riding, Alex\r\nTotal £23.40\r\nThursday, 13 March 2025\r\nPickup 23:05 Leeds Arena\r\nDrop-off 23:21 Leeds station\r\n";
        $doc = app(DocumentIntake::class)->store($raw, 'uber.eml', 'message/rfc822', 'gmail', ['from' => 'Uber Receipts <noreply@uber.example.test>', 'received_at' => '2025-03-13 23:40:00']);

        return GmailMessage::query()->create(['message_id' => 'm-'.$doc->id, 'search' => 'travel', 'email_from' => 'noreply@uber.example.test', 'subject' => 'Your trip',
            'sent_at' => '2025-03-13 23:40:00', 'document_id' => $doc->id, 'status' => 'stored']);
    }

    public function test_travel_emails_are_read_with_the_cheaper_model_whatever_the_main_one_is(): void
    {
        $message = $this->uberEmail();
        $this->ai->responses = [FakeAiClient::json(['items' => []])];

        (new ReadTravelEmail($message->id))->handle(app(TravelReader::class), app(Verifier::class));

        $this->assertCount(1, $this->ai->requests);
        $this->assertSame(AiConfig::TRAVEL_MODEL, $this->ai->requests[0]['model']);
        $this->assertNotSame(AiConfig::model(), AiConfig::TRAVEL_MODEL, 'Documents keep the main model');
        $this->assertSame('no_booking', $message->fresh()->status);
    }

    public function test_an_email_the_model_declines_is_no_booking_not_failed_and_can_be_read_again(): void
    {
        $message = $this->uberEmail();
        $this->app->instance(AiClient::class, new class implements AiClient
        {
            public function send(array $params): AiResult
            {
                throw new AiRefusal('The model declined this request. Try again, or read this one yourself.');
            }
        });

        app()->call([new ReadTravelEmail($message->id), 'handle']);

        $message->refresh();
        $this->assertSame('no_booking', $message->status);
        $this->assertSame(ReadTravelEmail::DECLINED, $message->error);
    }

    public function test_the_real_client_turns_a_refusal_into_ai_refusal(): void
    {
        $body = ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => AiConfig::TRAVEL_MODEL, 'content' => [],
            'stop_reason' => 'refusal', 'stop_sequence' => null, 'usage' => ['input_tokens' => 100, 'output_tokens' => 0]];
        $client = new AnthropicAiClient(['transporter' => new Guzzle(['handler' => HandlerStack::create(new MockHandler([
            new Response(200, ['Content-Type' => 'application/json'], json_encode($body)),
        ]))]), 'maxRetries' => 0]);
        $this->app->instance(AiClient::class, $client);
        $message = $this->uberEmail();

        app()->call([new ReadTravelEmail($message->id), 'handle']);

        $this->assertSame(['no_booking', ReadTravelEmail::DECLINED], [$message->fresh()->status, $message->fresh()->error]);
    }

    public function test_one_press_reads_every_failed_booking_email_again_and_nothing_else(): void
    {
        Queue::fake();
        $failed = $this->uberEmail();
        $failed->update(['status' => 'failed', 'error' => 'Bad request: too many parameters with union types']);
        $old = GmailMessage::query()->create(['message_id' => 'old', 'search' => 'hotels', 'sent_at' => '2023-05-01', 'document_id' => $failed->document_id, 'status' => 'failed', 'error' => 'x']);
        $work = GmailMessage::query()->create(['message_id' => 'po', 'search' => 'job_documents', 'sent_at' => '2025-03-01', 'document_id' => $failed->document_id, 'status' => 'failed', 'error' => 'x']);
        $noDoc = GmailMessage::query()->create(['message_id' => 'gone', 'search' => 'travel', 'sent_at' => '2025-03-01', 'status' => 'failed', 'error' => 'x']);
        $read = GmailMessage::query()->create(['message_id' => 'ok', 'search' => 'travel', 'sent_at' => '2025-03-01', 'document_id' => $failed->document_id, 'status' => 'read']);

        $this->actingAs(User::factory()->create())->get('/travel?year=2024-25')->assertInertia(fn ($page) => $page->where('gmail.failed', 2));
        $this->post('/travel/messages/read-failed')->assertSessionHas('success', 'Reading 2 emails again.');

        $this->assertSame(['stored', 'stored', 'failed', 'failed', 'read'], [$failed->fresh()->status, $old->fresh()->status, $work->fresh()->status, $noDoc->fresh()->status, $read->fresh()->status]);
        $this->assertNull($failed->fresh()->error);
        Queue::assertPushed(ReadTravelEmail::class, fn ($job) => $job->queue === 'reads');
        Queue::assertPushed(ReadTravelEmail::class, 2);

        // Pressed again before they're read: nothing is queued twice.
        $this->post('/travel/messages/read-failed')->assertSessionHas('success', 'They’re already being read.');
        Queue::assertPushed(ReadTravelEmail::class, 2);
    }

    public function test_the_re_read_needs_ai_reading_switched_on(): void
    {
        Queue::fake();
        Setting::put('ai_extraction', 'off');
        $failed = $this->uberEmail();
        $failed->update(['status' => 'failed']);

        $this->actingAs(User::factory()->create())->post('/travel/messages/read-failed')->assertSessionHas('error');
        $this->assertSame('failed', $failed->fresh()->status);
        Queue::assertNothingPushed();
    }

    public function test_the_re_read_waits_when_the_months_reading_budget_is_used_up(): void
    {
        Queue::fake();
        Setting::put('ai_monthly_cap_usd', 1.0);
        Setting::put('ai_usage_'.now()->format('Y_m'), ['input' => 0, 'output' => 0, 'usd' => 1.0, 'calls' => 1]);
        $failed = $this->uberEmail();
        $failed->update(['status' => 'failed']);

        $this->actingAs(User::factory()->create())->post('/travel/messages/read-failed')->assertSessionHas('error');
        $this->assertSame('failed', $failed->fresh()->status);
        Queue::assertNothingPushed();
    }

    private function trip(array $attrs = []): TravelItem
    {
        return TravelItem::query()->create($attrs + [
            'kind' => 'taxi', 'provider' => 'Uber', 'starts_on' => now()->subDays(30)->format('Y-m-d'), 'amount_minor' => 1840, 'currency' => 'GBP',
            'payment' => 'paid', 'source' => 'ai', 'status' => 'booked',
        ]);
    }

    public function test_no_payment_found_skips_trips_expend_suggested_are_personal_until_you_decide_otherwise(): void
    {
        $suggestedPersonal = $this->trip(['suggestion' => ['decision' => 'personal', 'job_id' => null, 'reasons' => ['No job that day']]]);
        $suggestedBusiness = $this->trip(['suggestion' => ['decision' => 'business', 'job_id' => null]]);
        $noSuggestion = $this->trip();
        $decidedBusiness = $this->trip(['suggestion' => ['decision' => 'personal'], 'decision' => 'business']);
        $decidedPersonal = $this->trip(['decision' => 'personal']);
        $recent = $this->trip(['starts_on' => now()->subDays(3)->format('Y-m-d')]);

        $keys = array_column(TodoList::everything(), 'key');
        $this->assertNotContains('missing:'.$suggestedPersonal->id, $keys);
        $this->assertContains('missing:'.$suggestedBusiness->id, $keys);
        $this->assertContains('missing:'.$noSuggestion->id, $keys);
        $this->assertContains('missing:'.$decidedBusiness->id, $keys, 'Your decision outranks the suggestion');
        $this->assertNotContains('missing:'.$decidedPersonal->id, $keys);
        $this->assertNotContains('missing:'.$recent->id, $keys);

        $ids = TravelItem::query()->paymentMissing()->pluck('id')->sort()->values()->all();
        $this->assertSame([$suggestedBusiness->id, $noSuggestion->id, $decidedBusiness->id], $ids);
        // The connections map uses the same rule.
        $this->assertSame([false, true, true, true, false, false], array_map(fn ($i) => $i->fresh()->paymentMissing(),
            [$suggestedPersonal, $suggestedBusiness, $noSuggestion, $decidedBusiness, $decidedPersonal, $recent]));
    }

    public function test_the_travel_searches_leave_out_marketing_senders_and_offers(): void
    {
        $travel = GmailScanner::SEARCHES['travel']['query'];
        $hotels = GmailScanner::SEARCHES['hotels']['query'];
        foreach (['rides-promotions.bolt.eu', 'rides-marketing.bolt.eu', 'crm.ba.com', 'marketing.easyjet.com'] as $sender) {
            $this->assertStringContainsString($sender, $travel);
        }
        foreach ([$travel, $hotels] as $query) {
            $this->assertStringContainsString('"special offer"', $query);
            // Only phrases: single words such as sale or deal are also towns a booking can name (Sale, Deal).
            $this->assertDoesNotMatchRegularExpression('/\\b(OR|\\()\\s*(sale|deal|deals|offer|offers|discount)\\b(?!")/i', $query);
        }
        $this->assertLessThan(GmailScanner::MAX_QUERY_LENGTH, strlen($travel));
    }
}
