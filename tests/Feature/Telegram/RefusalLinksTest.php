<?php

namespace Tests\Feature\Telegram;

use App\Domain\Telegram\Links;
use App\Domain\Todo\Fingerprints;
use App\Domain\Todo\TodoActions;
use App\Models\JobCandidate;
use App\Models\Opportunity;
use App\Models\Setting;
use App\Models\TravelItem;
use App\Models\User;
use App\Models\WorkJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * A refusal that sends you to a page carries its address, so Telegram (and the web's toaster) give it an Open button
 * for that page, and its words name the page the button opens.
 */
class RefusalLinksTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<array{method:string, data:array}> */
    private array $calls = [];

    protected function setUp(): void
    {
        parent::setUp();
        Setting::put('telegram_bot_token', '123:abc');
        Setting::put('telegram_chat_id', '42');
        Setting::put('telegram_webhook_secret', 'secret');
        Setting::put('telegram_buttons_on', true);
        Http::fake(['api.telegram.org/*' => function (Request $r) {
            $this->calls[] = ['method' => basename((string) parse_url($r->url(), PHP_URL_PATH)), 'data' => $r->data()];

            return Http::response(['ok' => true, 'result' => ['message_id' => count($this->calls)]]);
        }]);
    }

    /** Why the action was refused, in its words. */
    private function refusal(string $code, string $id): string
    {
        try {
            app(TodoActions::class)->run($code, $id);
        } catch (InvalidArgumentException $e) {
            return $e->getMessage();
        }
        $this->fail("{$code} {$id} wasn't refused");
    }

    private function stay(): TravelItem
    {
        return TravelItem::query()->create(['kind' => 'hotel', 'provider' => 'Premier Inn', 'reference' => 'P-1', 'status' => 'booked', 'starts_on' => '2026-11-10',
            'ends_on' => '2026-11-11', 'source' => 'manual', 'evidence' => []]);
    }

    private function candidate(array $sources = []): JobCandidate
    {
        return JobCandidate::query()->create(['status' => 'open', 'title' => 'Acme rig day', 'starts_on' => '2026-12-03', 'ends_on' => '2026-12-03', 'sources' => $sources, 'reasons' => ['why' => []]]);
    }

    public function test_refusals_that_send_you_somewhere_carry_its_link(): void
    {
        $job = WorkJob::query()->create(['title' => 'Arena load-in', 'starts_on' => '2026-11-14', 'ends_on' => '2026-11-14', 'status' => 'done']);
        $this->assertSame('That cost’s job has no client: say who it’s for on the job’s page. '.url('/jobs/'.$job->id), $this->refusal('cost_invoice_now', 'tx:999:j'.$job->id));
        $this->assertSame('That cost has no client, so there’s nothing to invoice: check it on the to-do list. '.url('/todo'), $this->refusal('cost_invoice_now', 'tx:999:c12345'));

        $this->assertSame('That can’t be undone from here: open the to-do list. '.url('/todo'), $this->refusal('todo_undo', 'finding:3'));

        $o = Opportunity::query()->create(['status' => 'enquiry', 'title' => 'Acme Awards', 'source' => 'gmail', 'found_by' => 'ai', 'evidence' => [],
            'fingerprint' => Str::random(40), 'first_seen_at' => '2026-11-01', 'last_seen_at' => '2026-11-01']);
        $this->assertSame('It isn’t offered or booked yet, so it wasn’t added: open it to add it as a job. '.url('/opportunities/'.$o->id), $this->refusal('opp_add', (string) $o->id));

        $stay = $this->stay();
        $this->assertSame('This one needs a look: open it in Stays & travel. '.url('/travel?year=2026-27'), $this->refusal('stay_accept', (string) $stay->id));
    }

    /** "Decide on the possible job …" names the page its button opens, wherever CandidateText::href points. */
    public function test_a_possible_job_whose_job_has_gone_names_where_to_decide(): void
    {
        $job = WorkJob::query()->create(['title' => 'Arena load-in', 'starts_on' => '2026-12-03', 'ends_on' => '2026-12-03', 'status' => 'cancelled']);
        $cases = [
            [$this->candidate(), 'in Connections: '.url('/connections?year=2026-27')],
            // From a calendar entry no longer in your calendar: the possible jobs.
            [$this->candidate([['key' => 'cal:x1', 'type' => 'calendar', 'id' => 'x1', 'label' => 'Acme rig day', 'date' => '2026-12-03', 'verified' => true]]), 'in Possible jobs: '.url('/jobs/finder')],
        ];
        foreach ($cases as [$c, $where]) {
            $this->assertSame('That job has been cancelled or deleted since, so nothing was added to it. Decide on the possible job '.$where,
                $this->refusal('cand_merge', $c->id.':'.$job->id));
        }
        $this->assertSame('Open Possible jobs', Links::words(url('/jobs/finder')));
    }

    /** Pressed in Telegram: the words without the address, and its button under them; the web gets the same words with it. */
    public function test_pressed_in_telegram_and_on_the_web_the_refusal_has_its_open_button(): void
    {
        $stay = $this->stay();
        $fp = Fingerprints::of('stay_accept', (string) $stay->id);

        $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'secret')->postJson('/hooks/telegram', ['callback_query' => [
            'id' => 'q1', 'data' => 't|stay_accept|'.$stay->id.'|'.$fp,
            'message' => ['message_id' => 7, 'date' => now()->getTimestamp(), 'chat' => ['id' => '42'], 'text' => 'Premier Inn, 10 Nov'],
        ]])->assertOk();

        $toast = collect($this->calls)->firstWhere('method', 'answerCallbackQuery')['data'];
        $this->assertSame('⚠ This one needs a look: open it in Stays & travel.', $toast['text']);
        $edit = collect($this->calls)->firstWhere('method', 'editMessageText')['data'];
        $this->assertSame("Premier Inn, 10 Nov\n\n⚠ This one needs a look: open it in Stays & travel.", $edit['text']);
        $this->assertSame([[['text' => 'Open Stays & travel', 'url' => url('/travel?year=2026-27')]]], $edit['reply_markup']['inline_keyboard']);

        $this->actingAs(User::factory()->create())->from('/todo')->post('/todo/stay_accept/'.$stay->id, ['fp' => $fp])
            ->assertSessionHas('error', 'This one needs a look: open it in Stays & travel. '.url('/travel?year=2026-27'));
    }
}
