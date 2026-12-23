<?php

namespace Tests\Feature\Statements;

use App\Domain\Ai\AiClient;
use App\Domain\Import\Importer;
use App\Domain\Import\NormalizedRow;
use App\Domain\Statements\StatementAccount;
use App\Domain\Statements\StatementCheck;
use App\Domain\Statements\StatementImport;
use App\Domain\Statements\StatementLine;
use App\Domain\Statements\StatementReads;
use App\Domain\Telegram\Telegram;
use App\Domain\Todo\TodoList;
use App\Models\Account;
use App\Models\AuditEvent;
use App\Models\BankTransaction;
use App\Models\Document;
use App\Models\ImportBatch;
use App\Models\Setting;
use App\Models\StatementRead;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Tests\Support\FakeAiClient;
use Tests\Support\MakesStatements;
use Tests\TestCase;

/**
 * Your own choices on a PDF statement: money in or out on a line Expend couldn't tell (kept through every re-read),
 * "Everything's already in Expend" for a statement with nothing new, and a warning when another of your accounts at
 * the same bank (or already holding its lines) may be the right one. Made-up data only.
 */
class StatementOwnerFixesTest extends TestCase
{
    use MakesStatements;
    use RefreshDatabase;

    /** Two £10 transfers between the same balances: either could be money in, so the text alone can't tell. */
    private const TWO_WAYS = "Acme Bank statement\nAlex Smith\nSort code 01-02-03 Account number 87654321\nStatement period 1 April 2024 to 30 April 2024\n"
        ."Opening balance 1,000.00\nClosing balance 1,000.00\n02 Apr 2024 TRANSFER TO SAVINGS 10.00\n02 Apr 2024 TRANSFER FROM SAVINGS 10.00 1,000.00";

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Setting::put('ai_extraction', 'off');
        $this->actingAs(User::factory()->create());
    }

    private function read(Document $doc): StatementRead
    {
        return app(StatementReads::class)->prepare($doc, false);
    }

    private function preview(StatementRead $r, ?Account $a = null): array
    {
        return app(StatementImport::class)->preview($r->fresh(), $a);
    }

    private function line(StatementRead $r, string $words): array
    {
        return collect($this->preview($r)['lines'])->first(fn ($l) => str_contains($l['description'], $words));
    }

    private function say(Document $doc, array $line, string $direction, bool $suggested = false)
    {
        return $this->post('/imports/statements/'.$doc->id.'/direction', ['line' => $line['key'], 'direction' => $direction, 'suggested' => $suggested]);
    }

    // 1. Money in or out, chosen by you.

    public function test_you_say_money_in_or_out_and_the_balances_suggest_the_other_line(): void
    {
        $a = $this->bank(['last4' => '4321']);
        $doc = $this->statementDoc(self::TWO_WAYS, 'two-ways.pdf', 'bank_statement');
        $r = $this->read($doc);
        $this->assertSame(['needs_ai', 'direction'], [$r->status, StatementReads::needs($r)]);
        $this->assertSame(2, StatementReads::unsure($r));

        // Either way adds up, so nothing is suggested yet.
        $to = $this->line($r, 'TO SAVINGS');
        $this->assertTrue($to['unsure']);
        $this->assertNull($to['suggest']);
        $this->assertNull($to['direction']);

        $this->say($doc, $to, 'out')->assertSessionHas('success', 'Saved as money out. 1 line still needs you to say.');
        $r = $r->fresh();
        $this->assertSame(['two-ways' => 'out'], ['two-ways' => $r->directions[$to['key']]]);
        $from = $this->line($r, 'FROM SAVINGS');
        $this->assertSame('in', $from['suggest'], 'with one line settled, the balances settle the other');
        $this->assertTrue($from['unsure']);
        $this->assertSame(1, $this->preview($r)['unsure']);
        $this->assertSame('needs_ai', $r->status, 'a suggestion is never used on its own');

        $this->say($doc, $from, 'in', true)->assertSessionHas('success', 'Saved as money in. It adds up now.');
        $r = $r->fresh();
        $this->assertSame(['read', 'passed', null], [$r->status, $r->check_status, $r->error]);
        $this->assertSame([-1000, 1000], array_column($r->lines, 'amount_pence'));
        $this->assertSame([null, null], array_column($r->lines, 'note'));
        $this->assertSame('ready', StatementReads::needs($r));
        $row = $this->line($r, 'FROM SAVINGS');
        $this->assertSame(['in', false], [$row['direction'], $row['unsure']]);

        $events = AuditEvent::query()->where('action', 'statement.direction_set')->orderBy('id')->get();
        $this->assertCount(2, $events);
        $this->assertSame(['direction' => 'out', 'status' => 'needs_ai'], array_intersect_key($events[0]->after, ['direction' => 1, 'status' => 1]));
        $this->assertSame('read', $events[1]->after['status']);
        $this->assertSame('Used Expend’s suggestion: it makes the statement add up', $events[1]->reason);
        $this->assertSame(1000, $events[1]->after['amount_pence']);

        // You can change your mind until it's imported.
        $this->say($doc, $this->line($r, 'TO SAVINGS'), 'in')->assertSessionHas('success', 'Saved as money in. It doesn’t add up yet: check the lines you set.');
        $this->assertSame([1000, 1000], array_column($r->fresh()->lines, 'amount_pence'));
        $this->assertSame(['partial', 'failed', 'check'], [$r->fresh()->status, $r->fresh()->check_status, StatementReads::needs($r->fresh())],
            'it no longer adds up: yours to look at, not sent for an AI read');
        $this->say($doc, $this->line($r, 'TO SAVINGS'), 'out');

        $hash = $this->preview($r, $a)['plan_hash'];
        $this->post('/imports/statements/'.$doc->id.'/import', ['account_id' => $a->id, 'plan_hash' => $hash])->assertRedirect('/imports');
        $this->assertSame([-1000, 1000], BankTransaction::query()->orderBy('id')->pluck('amount_pence')->map(fn ($p) => (int) $p)->all());
        $this->say($doc, $this->line($r, 'TO SAVINGS'), 'in')
            ->assertSessionHas('error', 'Lines from this statement are imported. Undo the import on the Imports page first, then change it.');
    }

    public function test_choices_are_kept_through_a_re_read_and_a_choice_for_a_line_no_longer_there_is_ignored(): void
    {
        $doc = $this->statementDoc(self::TWO_WAYS, 'two-ways.pdf', 'bank_statement');
        $r = $this->read($doc);
        $this->say($doc, $this->line($r, 'TO SAVINGS'), 'out');
        $this->say($doc, $this->line($r->fresh(), 'FROM SAVINGS'), 'in');
        $ghost = str_repeat('a', 40).'-1';
        $r->fresh()->update(['directions' => $r->fresh()->directions + [$ghost => 'in']]);

        // Read by an older reader: ledger:find-statements reads it again, and your choices hold.
        $r->fresh()->update(['text_sha' => str_repeat('0', 64)]);
        $this->assertTrue(StatementReads::stale($r->fresh()));
        $this->artisan('ledger:find-statements')->assertSuccessful();
        $again = $r->fresh();
        $this->assertSame(StatementReads::textKey($doc), $again->text_sha, 'read again');
        $this->assertSame(['read', 'passed'], [$again->status, $again->check_status]);
        $this->assertSame([-1000, 1000], array_column($again->lines, 'amount_pence'));
        $this->assertSame('in', $again->directions[$ghost], 'a choice for a line not there is kept, and does nothing');

        // A choice for a line that's gone is refused in words.
        $this->post('/imports/statements/'.$doc->id.'/direction', ['line' => $ghost, 'direction' => 'out'])
            ->assertSessionHas('error', 'That line isn’t on the statement any more. Reload the page.');
        $this->post('/imports/statements/'.$doc->id.'/direction', ['line' => 'nonsense', 'direction' => 'sideways'])->assertSessionHasErrors(['line', 'direction']);
        // A line the balances already settled isn't yours to flip here.
        $sure = $this->statementDoc($this->aprilText(), 'april.pdf', 'bank_statement');
        $read = $this->read($sure);
        $this->post('/imports/statements/'.$sure->id.'/direction', ['line' => $this->line($read, 'TESCO')['key'], 'direction' => 'in'])
            ->assertSessionHas('error', 'Expend already knows which way that line went. Reload the page.');
    }

    public function test_line_keys_come_from_the_line_not_its_place_and_twin_lines_keep_apart(): void
    {
        $l = fn (string $words, int $pence) => new StatementLine(CarbonImmutable::parse('2024-04-02'), '02 Apr 2024', '02 Apr 2024 '.$words, $pence);
        $keys = StatementReads::keys([$l('COFFEE CO 3.20', -320), $l('COFFEE  CO 3.20', 320), $l('TESCO 1.00', -100)]);
        $moved = StatementReads::keys([$l('TESCO 1.00', -100), $l('COFFEE CO 3.20', -320)]);
        $this->assertSame($keys[2], $moved[0], 'the same line has the same key wherever it is');
        $this->assertSame($keys[0], $moved[1]);
        $this->assertNotSame($keys[0], $keys[1], 'two lines alike are #1 and #2');
        $this->assertStringEndsWith('-2', $keys[1]);

        // The balances settle it only where exactly one way adds up.
        $lines = [$l('A 10.00', -1000), $l('B 10.00', -1000)];
        $this->assertNull(StatementCheck::settle(100000, 100000, $lines, [0, 1]));
        $this->assertSame([0 => 1, 1 => 1], StatementCheck::settle(100000, 102000, $lines, [0, 1]));
        $this->assertSame([1 => 1], StatementCheck::settle(100000, 100000, $lines, [1]));
        $this->assertNull(StatementCheck::settle(null, 100000, $lines, [0]));
    }

    public function test_an_ai_read_keeps_your_choices_and_your_choice_wins_for_its_line(): void
    {
        $doc = $this->statementDoc(self::TWO_WAYS, 'two-ways.pdf', 'bank_statement');
        $r = $this->read($doc);
        $this->say($doc, $this->line($r, 'TO SAVINGS'), 'out');

        $ai = new FakeAiClient([FakeAiClient::json(['bank' => 'Acme Bank', 'account_last4' => '4321', 'currency' => 'GBP', 'period_start' => '', 'period_end' => '', 'period_text' => '',
            'opening' => ['pence' => null, 'text' => ''], 'closing' => ['pence' => null, 'text' => ''], 'lines' => [
                ['date' => '2024-04-02', 'date_text' => '02 Apr 2024', 'text' => '02 Apr 2024 TRANSFER TO SAVINGS 10.00', 'amount_pence' => 1000, 'balance_pence' => null],
                ['date' => '2024-04-02', 'date_text' => '02 Apr 2024', 'text' => '02 Apr 2024 TRANSFER FROM SAVINGS 10.00 1,000.00', 'amount_pence' => -1000, 'balance_pence' => 100000],
            ]])]);
        $this->app->instance(AiClient::class, $ai);
        Setting::put('anthropic_api_key', 'sk-ant-test');
        Setting::put('ai_extraction', 'manual');

        $read = app(StatementReads::class)->readWithAi($r->fresh());
        $this->assertSame('ai', $read->method);
        // Your "money out" stands; the AI's other line goes the way that makes it add up... except it said out too.
        $this->assertSame(-1000, $read->lines[0]['amount_pence'], 'your choice wins over the AI for that line');
        $this->assertSame('out', $read->directions[$this->line($read, 'TO SAVINGS')['key']]);
        $this->assertSame('failed', $read->check_status, 'the AI said money out on the other line too, so it doesn’t add up');

        // Changing your mind on an AI read checks it again with the AI's lines (no new AI read). A line the AI settled
        // and you didn't choose stays the AI's.
        $this->say($doc, $this->line($read, 'FROM SAVINGS'), 'in')->assertSessionHas('error', 'Expend already knows which way that line went. Reload the page.');
        $this->say($doc, $this->line($read, 'TO SAVINGS'), 'in')->assertSessionHas('success');
        $read = $read->fresh();
        $this->assertCount(1, $ai->requests);
        $this->assertSame(['ai', 'read', 'passed'], [$read->method, $read->status, $read->check_status]);
        $this->assertSame([1000, -1000], array_column($read->lines, 'amount_pence'));
    }

    public function test_telegram_and_the_to_do_ask_you_to_say_money_in_or_out(): void
    {
        $doc = $this->statementDoc(self::TWO_WAYS, 'two-ways.pdf', 'bank_statement');
        $r = $this->read($doc);
        $words = Telegram::statementSummary($r);
        $this->assertStringContainsString('Two lines need you to say money in or out. Open it in the app and press Money in or Money out on each:', $words);
        $this->assertStringNotContainsString('Read with AI', $words, 'AI reading is off');
        Setting::put('anthropic_api_key', 'sk-ant-test');
        Setting::put('ai_extraction', 'manual');
        $this->assertStringContainsString('on each, or press Read with AI there:', Telegram::statementSummary($r));

        $item = collect(TodoList::build(50)['items'])->firstWhere('key', 'statements:waiting');
        $this->assertStringContainsString('1 needs you to say whether some lines were money in or out.', $item['detail']);
        $this->get('/imports')->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->where('statements.list.0.needs', 'direction'));
    }

    // 2. A statement that's already all in Expend.

    private function importedApril(Account $a): void
    {
        $r = $this->read($this->statementDoc($this->aprilText(), 'april.pdf', 'bank_statement'));
        app(StatementImport::class)->commit($r->fresh(), $a, [], $this->preview($r, $a)['plan_hash']);
    }

    public function test_a_statement_already_all_in_expend_can_be_marked_done_and_undone(): void
    {
        $a = $this->bank(['last4' => '4321']);
        $this->importedApril($a);
        $doc = $this->statementDoc($this->aprilText(), 'april-again.pdf', 'bank_statement');
        $r = $this->read($doc);
        $p = $this->preview($r, $a);
        $this->assertSame([0, 5], [$p['counts']['new'], $p['counts']['same']]);
        $this->assertSame('1 bank statement waiting to import', collect(TodoList::build(50)['items'])->firstWhere('key', 'statements:waiting')['title']);

        // An out-of-date page is refused.
        $this->post('/imports/statements/'.$doc->id.'/done', ['account_id' => $a->id, 'plan_hash' => sha1('old')])
            ->assertSessionHas('error', 'Something changed since this page loaded, so nothing was marked. Check it again.');
        $this->post('/imports/statements/'.$doc->id.'/done', ['account_id' => $a->id, 'plan_hash' => $p['plan_hash']])
            ->assertSessionHas('success', 'Marked done: everything on april-again.pdf is already in Expend.');
        $r = $r->fresh();
        $this->assertNotNull($r->covered_at);
        $this->assertSame($a->id, $r->covered_account_id);
        $this->assertSame('covered', StatementReads::needs($r));
        $this->assertEquals(['covered_account_id' => $a->id, 'account' => 'Acme Business', 'same' => 5],
            array_intersect_key(AuditEvent::query()->where('action', 'statement.covered')->sole()->after, ['covered_account_id' => 1, 'account' => 1, 'same' => 1]));

        // Off the waiting list, the to-do list and Telegram's count; still shown as done.
        $this->assertFalse(StatementReads::waiting()->contains('id', $doc->id));
        $this->assertNull(collect(TodoList::build(50)['items'])->firstWhere('key', 'statements:waiting'));
        $this->get('/imports')->assertInertia(fn (AssertableInertia $p) => $p->where('statements.list', [])
            ->where('statements.done.0.document_id', $doc->id)->where('statements.done.0.account', 'Acme Business'));
        $this->get('/imports/statements/'.$doc->id)->assertInertia(fn (AssertableInertia $p) => $p->where('statement.covered.account', 'Acme Business')
            ->where('statement.needs', 'covered'));
        $this->get('/documents/'.$doc->id)->assertInertia(fn (AssertableInertia $p) => $p->where('statement.needs', 'covered')
            ->where('statement.covered.account', 'Acme Business'));
        $this->assertStringContainsString('You marked it done', Telegram::statementSummary($r));

        // Your decision holds: not read again on its own, nothing imported from it, no AI read.
        $r->update(['text_sha' => str_repeat('0', 64)]);
        $this->artisan('ledger:find-statements')->assertSuccessful();
        $this->assertSame(str_repeat('0', 64), $r->fresh()->text_sha);
        $this->assertSame($r->id, $this->read($doc->fresh())->id);
        $this->assertSame(str_repeat('0', 64), $r->fresh()->text_sha);
        $this->assertSame('You marked this statement as already in Expend. Press Not done after all first, then import it.',
            rescue(fn () => app(StatementImport::class)->commit($r->fresh(), $a, [], $p['plan_hash']), fn ($e) => $e->getMessage(), false));
        $this->post('/imports/statements/'.$doc->id.'/read')->assertSessionHas('error', 'You marked this statement as already in Expend. Press Not done after all first.');

        // Not done after all: back on the list.
        $this->post('/imports/statements/'.$doc->id.'/not-done')->assertSessionHas('success', 'april-again.pdf is back on the list of statements waiting to import.');
        $this->assertNull($r->fresh()->covered_at);
        $this->assertTrue(StatementReads::waiting()->contains('id', $doc->id));
        $this->assertSame(1, AuditEvent::query()->where('action', 'statement.uncovered')->count());
        $this->post('/imports/statements/'.$doc->id.'/not-done')->assertSessionHas('error', 'This statement isn’t marked as done. Reload the page.');
    }

    public function test_marking_done_is_refused_while_there_are_new_lines_and_not_a_statement_clears_it(): void
    {
        $a = $this->bank(['last4' => '4321']);
        $doc = $this->statementDoc($this->aprilText(), 'april.pdf', 'bank_statement');
        $r = $this->read($doc);
        $this->post('/imports/statements/'.$doc->id.'/done', ['account_id' => $a->id, 'plan_hash' => $this->preview($r, $a)['plan_hash']])
            ->assertSessionHas('error', '5 lines on this statement aren’t in Expend yet, so it isn’t done. Import them instead.');
        $this->assertNull($r->fresh()->covered_at);

        $this->importedApril($a);
        $again = $this->statementDoc($this->aprilText(), 'april-again.pdf', 'bank_statement');
        $r2 = $this->read($again);
        app(StatementImport::class)->cover($r2, $a, $this->preview($r2, $a)['plan_hash']);
        $this->post('/imports/statements/'.$again->id.'/not-a-statement')->assertRedirect('/imports');
        $r2 = $r2->fresh();
        $this->assertNotNull($r2->dismissed_at);
        $this->assertNull($r2->covered_at, 'not a statement, so not one that’s done either');
        $this->assertSame(1, AuditEvent::query()->where('action', 'statement.uncovered')->count());
    }

    // 3. Another account at the same bank, or already holding the lines.

    private function fromCsv(Account $a, array $rows): ImportBatch
    {
        $path = tempnam(sys_get_temp_dir(), 'csv');
        file_put_contents($path, json_encode($rows));
        $normal = array_map(fn ($r, $i) => new NormalizedRow(CarbonImmutable::parse($r[0]), null, $r[1], null, null, $r[2], null, null, null, null, ['csv' => true], $i + 1),
            $rows, array_keys($rows));

        return app(Importer::class)->store($a, $normal, $path, 'feed.csv', null, ['status' => 'passed', 'notes' => null], $rows[0][0], end($rows)[0]);
    }

    public function test_a_new_account_at_the_same_bank_needs_you_to_say_so(): void
    {
        $feed = $this->bank(['name' => 'Acme Bank Alex', 'provider' => 'other', 'last4' => null]);
        $doc = $this->statementDoc($this->aprilText(), 'april.pdf', 'bank_statement');
        $r = $this->read($doc);
        $this->assertSame('Acme Bank', $r->bank);
        $this->assertSame([['id' => $feed->id, 'name' => 'Acme Bank Alex']], $this->preview($r)['same_bank']);

        $new = ['name' => 'Acme Business Current', 'kind' => 'bank', 'provider' => 'other', 'last4' => '4321'];
        $this->post('/imports/statements/'.$doc->id.'/account/new', $new)
            ->assertSessionHas('error', 'You already have Acme Bank Alex at Acme Bank. Choose it above, or say you want a new account as well.');
        $this->assertSame(1, Account::query()->count());
        $this->post('/imports/statements/'.$doc->id.'/account/new', $new + ['confirm_same_bank' => true])->assertSessionHas('success', 'Added Acme Business Current.');
        $this->assertSame('Acme Business Current', $r->fresh()->account?->name);

        // The page says so, and Import is still yours to press.
        $p = $this->preview($r);
        $this->assertContains('You already have Acme Bank Alex. Lines already there won’t be checked against this account.', $p['warnings']);
        $this->assertTrue($p['ok']);
    }

    public function test_lines_already_in_another_account_are_counted_as_a_warning(): void
    {
        $feed = $this->bank(['name' => 'Acme Bank Alex', 'provider' => 'other', 'last4' => null]);
        $this->fromCsv($feed, [['2024-04-02', 'TESCO STORES LONDON', -1250], ['2024-04-04', 'COFFEE CO LONDON', -320], ['2024-04-09', 'ELSEWHERE', -999]]);
        $chosen = $this->bank(['name' => 'Acme Business', 'last4' => '4321']);
        $r = $this->read($this->statementDoc($this->aprilText(), 'april.pdf', 'bank_statement'));

        $p = $this->preview($r);
        $this->assertSame($chosen->id, $p['account']['selected']);
        $this->assertSame([['account_id' => $feed->id, 'name' => 'Acme Bank Alex', 'count' => 2]], $p['elsewhere']);
        $this->assertContains('2 of these lines are already in Acme Bank Alex. Is this the right account?', $p['warnings']);
        $this->assertSame(5, $p['counts']['new'], 'a warning only: they’re still new in this account');
        $this->assertTrue($p['ok']);

        // Choosing the other account: its lines are "already in Expend", and the warning is about the other one.
        $p = $this->preview($r, $feed);
        $this->assertSame(2, $p['counts']['same']);
        $this->assertSame([], $p['elsewhere']);
        $this->assertSame([], $p['warnings'], 'Acme Business ends 4321, like the statement, so it isn’t a same-bank warning');
    }

    // Review fixes.

    /** The text gives no opening or closing balance Expend knows, so only an AI read finds them. */
    private const AI_BALANCES = "Acme Bank statement\nAlex Smith\nAccount number 87654321\nStatement period 1 April 2024 to 30 April 2024\n"
        ."Money at start 1,000.00\n02 Apr 2024 TRANSFER TO SAVINGS 10.00\n03 Apr 2024 CAFE NERO 5.00\nMoney at end 985.00";

    private function aiOn(array $answer): FakeAiClient
    {
        $ai = new FakeAiClient([FakeAiClient::json($answer)]);
        $this->app->instance(AiClient::class, $ai);
        Setting::put('anthropic_api_key', 'sk-ant-test');
        Setting::put('ai_extraction', 'manual');

        return $ai;
    }

    public function test_changing_a_choice_on_an_ai_read_keeps_the_balances_the_ai_found(): void
    {
        $doc = $this->statementDoc(self::AI_BALANCES, 'balances.pdf', 'bank_statement');
        $r = $this->read($doc);
        $this->assertSame(['needs_ai', null], [$r->status, $r->opening_pence]);
        $key = $this->line($r, 'TO SAVINGS')['key'];
        $this->say($doc, ['key' => $key], 'out')->assertSessionHas('success');

        $ai = $this->aiOn(['bank' => 'Acme Bank', 'account_last4' => '4321', 'currency' => 'GBP', 'period_start' => '', 'period_end' => '', 'period_text' => '',
            'opening' => ['pence' => 100000, 'text' => 'Money at start 1,000.00'], 'closing' => ['pence' => 98500, 'text' => 'Money at end 985.00'], 'lines' => [
                ['date' => '2024-04-02', 'date_text' => '02 Apr 2024', 'text' => '02 Apr 2024 TRANSFER TO SAVINGS 10.00', 'amount_pence' => -1000, 'balance_pence' => null],
                ['date' => '2024-04-03', 'date_text' => '03 Apr 2024', 'text' => '03 Apr 2024 CAFE NERO 5.00', 'amount_pence' => -500, 'balance_pence' => null],
            ]]);
        $read = app(StatementReads::class)->readWithAi($r->fresh());
        $this->assertSame(['ai', 'read', 'passed', 100000, 98500], [$read->method, $read->status, $read->check_status, $read->opening_pence, $read->closing_pence]);
        $period = [$read->period_start->format('Y-m-d'), $read->period_end->format('Y-m-d')];

        // In, then back to out: the lines are as they were, and so is everything the AI read found.
        $this->say($doc, ['key' => $key], 'in')->assertSessionHas('success', 'Saved as money in. It doesn’t add up yet: check the lines you set.');
        $this->assertSame(['partial', 'failed', 100000, 98500], [$read->fresh()->status, $read->fresh()->check_status, $read->fresh()->opening_pence, $read->fresh()->closing_pence]);
        $this->say($doc, ['key' => $key], 'out')->assertSessionHas('success', 'Saved as money out. It adds up now.');
        $read = $read->fresh();
        $this->assertSame(['ai', 'read', 'passed', null], [$read->method, $read->status, $read->check_status, $read->error]);
        $this->assertSame([100000, 98500], [$read->opening_pence, $read->closing_pence]);
        $this->assertSame($period, [$read->period_start->format('Y-m-d'), $read->period_end->format('Y-m-d')]);
        $this->assertSame([-1000, -500], array_column($read->lines, 'amount_pence'));
        $this->assertCount(1, $ai->requests, 'no new AI read');
    }

    public function test_choices_made_while_an_ai_read_is_running_are_the_ones_kept(): void
    {
        $doc = $this->statementDoc(self::TWO_WAYS, 'two-ways.pdf', 'bank_statement');
        $r = $this->read($doc);
        $this->aiOn(['bank' => 'Acme Bank', 'account_last4' => '4321', 'currency' => 'GBP', 'period_start' => '', 'period_end' => '', 'period_text' => '',
            'opening' => ['pence' => null, 'text' => ''], 'closing' => ['pence' => null, 'text' => ''], 'lines' => [
                ['date' => '2024-04-02', 'date_text' => '02 Apr 2024', 'text' => '02 Apr 2024 TRANSFER TO SAVINGS 10.00', 'amount_pence' => 1000, 'balance_pence' => null],
                ['date' => '2024-04-02', 'date_text' => '02 Apr 2024', 'text' => '02 Apr 2024 TRANSFER FROM SAVINGS 10.00 1,000.00', 'amount_pence' => -1000, 'balance_pence' => 100000],
            ]]);
        // The AI read started from the read as it was; you said money out and money in while it ran.
        $stale = $r->fresh();
        $this->say($doc, $this->line($r, 'TO SAVINGS'), 'out');
        $this->say($doc, $this->line($r->fresh(), 'FROM SAVINGS'), 'in');

        $read = app(StatementReads::class)->readWithAi($stale)->fresh();
        $this->assertSame('ai', $read->method);
        $this->assertSame([-1000, 1000], array_column($read->lines, 'amount_pence'), 'your choices, not the AI’s');
        $this->assertSame(['read', 'passed'], [$read->status, $read->check_status]);
        $this->assertSame(['out', 'in'], array_column($this->preview($read)['lines'], 'direction'));
    }

    public function test_a_read_that_finishes_after_you_marked_it_done_changes_nothing(): void
    {
        $a = $this->bank(['last4' => '4321']);
        $this->importedApril($a);
        $doc = $this->statementDoc($this->aprilText(), 'april-again.pdf', 'bank_statement');
        $r = $this->read($doc);
        $stale = $r->fresh();
        app(StatementImport::class)->cover($r->fresh(), $a, $this->preview($r, $a)['plan_hash']);
        $before = $r->fresh()->only(['method', 'status', 'lines', 'text_sha']);

        $this->aiOn(['bank' => 'Acme Bank', 'account_last4' => '4321', 'currency' => 'GBP', 'period_start' => '', 'period_end' => '', 'period_text' => '',
            'opening' => ['pence' => null, 'text' => ''], 'closing' => ['pence' => null, 'text' => ''], 'lines' => []]);
        $read = app(StatementReads::class)->readWithAi($stale);
        $this->assertNotNull($read->covered_at);
        $this->assertSame($before, $read->fresh()->only(['method', 'status', 'lines', 'text_sha']));
        $this->assertSame(0, AuditEvent::query()->where('action', 'statement.read')->where('subject_id', $r->id)->where('actor', 'ai')->count());
    }

    public function test_bringing_an_undone_import_back_clears_already_in_expend(): void
    {
        $a = $this->bank(['last4' => '4321']);
        $doc = $this->statementDoc($this->aprilText(), 'april.pdf', 'bank_statement');
        $r = $this->read($doc);
        $batch = app(StatementImport::class)->commit($r->fresh(), $a, [], $this->preview($r, $a)['plan_hash']);
        app(Importer::class)->revert($batch, 'Wrong account');
        // Its lines came in from another copy since, so this one is all in Expend: you mark it done.
        $this->importedApril($a);
        app(StatementImport::class)->cover($r->fresh(), $a, $this->preview($r, $a)['plan_hash']);
        $this->assertNotNull($r->fresh()->covered_at);

        app(Importer::class)->restore($batch->fresh(), 'Brought back');
        $this->assertSame('committed', $batch->fresh()->status);
        $this->assertNull($r->fresh()->covered_at, 'imported again, so not marked done as well');
        $this->assertSame('The import was brought back', AuditEvent::query()->where('action', 'statement.uncovered')->sole()->reason);
        $this->get('/imports')->assertInertia(fn (AssertableInertia $p) => $p->where('statements.done', []));
    }

    public function test_marking_done_is_refused_when_it_does_not_add_up_or_a_line_was_not_found(): void
    {
        $a = $this->bank(['last4' => '4321']);
        $this->importedApril($a);
        $doc = $this->statementDoc($this->aprilText(), 'april-again.pdf', 'bank_statement');
        $r = $this->read($doc);
        $hash = fn () => $this->preview($r, $a)['plan_hash'];

        $r->update(['check_status' => 'failed', 'status' => 'partial', 'check_notes' => 'It is 1p out.']);
        $this->post('/imports/statements/'.$doc->id.'/done', ['account_id' => $a->id, 'plan_hash' => $hash()])
            ->assertSessionHas('error', 'This statement doesn’t add up, so Expend can’t say it’s all in. Some lines may be missing: check it first.');

        $lines = $r->fresh()->lines;
        $lines[0]['grounded'] = false;
        $r->fresh()->update(['lines' => $lines]);
        $this->post('/imports/statements/'.$doc->id.'/done', ['account_id' => $a->id, 'plan_hash' => $hash()])
            ->assertSessionHas('error', '1 line couldn’t be checked against the statement’s text, so Expend can’t say it’s all in. Read it again, or check it yourself.');
        $this->assertNull($r->fresh()->covered_at);
        $this->assertSame(0, AuditEvent::query()->where('action', 'statement.covered')->count());
    }

    public function test_your_choices_that_do_not_add_up_are_held_on_import(): void
    {
        $a = $this->bank(['last4' => '4321']);
        $doc = $this->statementDoc(self::TWO_WAYS, 'two-ways.pdf', 'bank_statement');
        $r = $this->read($doc);
        $this->say($doc, $this->line($r, 'TO SAVINGS'), 'in');
        $this->say($doc, $this->line($r->fresh(), 'FROM SAVINGS'), 'in')->assertSessionHas('success', 'Saved as money in. It doesn’t add up yet: check the lines you set.');
        $r = $r->fresh();
        $this->assertSame(['partial', 'failed', 'check'], [$r->status, $r->check_status, StatementReads::needs($r)]);
        $p = $this->preview($r, $a);
        $this->assertTrue($p['ok'], 'Import is offered, and holds it');

        $this->post('/imports/statements/'.$doc->id.'/import', ['account_id' => $a->id, 'plan_hash' => $p['plan_hash']])->assertRedirect('/imports');
        $this->assertSame('quarantined', ImportBatch::query()->where('document_id', $doc->id)->sole()->status);
    }

    public function test_the_same_bank_is_matched_on_whole_words_not_inside_another_name(): void
    {
        $rbs = $this->bank(['name' => 'Royal Bank of Scotland Business', 'provider' => 'other', 'last4' => null]);
        $bos = $this->bank(['name' => 'Bank of Scotland Alex', 'provider' => 'other', 'last4' => null]);
        $joanna = $this->bank(['name' => 'Joanna savings', 'provider' => 'other', 'last4' => null]);
        $purchases = $this->bank(['name' => 'Purchases', 'provider' => 'other', 'last4' => null]);
        $wise = $this->bank(['name' => 'Everyday', 'provider' => 'wise', 'last4' => null]);

        $this->assertFalse(StatementAccount::fromBank($rbs, 'Bank of Scotland'), 'a longer bank’s name');
        $this->assertTrue(StatementAccount::fromBank($bos, 'Bank of Scotland'));
        $this->assertTrue(StatementAccount::fromBank($rbs, 'Royal Bank of Scotland'));
        $this->assertFalse(StatementAccount::fromBank($joanna, 'ANNA'), 'inside a word');
        $this->assertFalse(StatementAccount::fromBank($purchases, 'Chase'));
        $this->assertTrue(StatementAccount::fromBank($wise, 'Wise'), 'by its provider');
        $this->assertFalse(StatementAccount::fromBank($wise, 'Otherwise Bank'));
    }
}
