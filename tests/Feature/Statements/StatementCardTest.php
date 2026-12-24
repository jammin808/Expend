<?php

namespace Tests\Feature\Statements;

use App\Domain\Ai\AiClient;
use App\Domain\Ai\Assistant;
use App\Domain\Documents\DocumentIntake;
use App\Domain\Import\CsvReader;
use App\Domain\Import\Importer;
use App\Domain\Import\ProfileDetector;
use App\Domain\Ledger\Reconciler;
use App\Domain\Statements\StatementAccount;
use App\Domain\Statements\StatementCheck;
use App\Domain\Statements\StatementImport;
use App\Domain\Statements\StatementReads;
use App\Domain\Statements\StatementSpotter;
use App\Domain\Statements\StatementTextParser;
use App\Domain\Telegram\Telegram;
use App\Models\Account;
use App\Models\AuditEvent;
use App\Models\BankTransaction;
use App\Models\ImportBatch;
use App\Models\Setting;
use App\Models\StatementBalance;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Tests\Support\FakeAiClient;
use Tests\Support\MakesStatements;
use Tests\TestCase;

/**
 * Credit card statements from PDF, read and checked as bank ones are: spending negative and payments and refunds
 * positive (as a card's CSV is imported), the previous and new balance as what's owed, into a card account only.
 */
class StatementCardTest extends TestCase
{
    use MakesStatements;
    use RefreshDatabase;

    private int $sent = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Setting::put('ai_extraction', 'off');
        $this->actingAs(User::factory()->create());
    }

    /** @return list<array{0:string, 1:?string, 2:int}> each line's made day, the day it went through, and amount */
    private function lineRows(array $lines): array
    {
        return array_map(fn (array $l) => [$l['date'], $l['posted'] ?? null, $l['amount_pence']], $lines);
    }

    public function test_an_amex_like_statement_with_two_dates_and_cr_reads_with_card_signs_and_adds_up(): void
    {
        $doc = $this->statementDoc($this->amexText(), 'card-statement-2024-04.pdf');
        $this->assertTrue(StatementSpotter::looks($doc), 'a card statement is spotted');
        $read = app(StatementReads::class)->prepare($doc, false);

        $this->assertSame(['read', 'text', 'passed', 'credit_card'], [$read->status, $read->method, $read->check_status, $read->kind]);
        $this->assertSame(['American Express', '1005', 51230, 59110], [$read->bank, $read->account_last4, $read->opening_pence, $read->closing_pence]);
        $this->assertSame([
            ['2024-03-29', '2024-04-01', -4599], ['2024-04-02', '2024-04-03', -1250], ['2024-04-04', '2024-04-05', -22150],
            ['2024-04-05', '2024-04-05', 20000], ['2024-04-20', '2024-04-21', 2150], ['2024-04-28', '2024-04-29', -2031],
        ], $this->lineRows($read->lines));
        $this->assertSame([null], array_values(array_unique(array_column($read->lines, 'balance_pence'))), 'a card line has no running balance');
        $this->assertSame('AMAZON MARKETPLACE', StatementImport::lines($read)[0]->description(), 'both dates left out of the words');
        $this->assertSame('PAYMENT RECEIVED - THANK YOU', StatementImport::lines($read)[3]->description());
        $this->assertSame('previous balance £512.30 owed, new balance £591.10 owed', StatementReads::balanceWords($read));
    }

    public function test_a_barclaycard_like_statement_with_a_lost_credits_column_is_settled_by_its_words_and_balances(): void
    {
        $read = app(StatementReads::class)->prepare($this->statementDoc($this->barclaycardText(), 'barclaycard-2024-04.pdf', 'bank_statement'), false);

        $this->assertSame(['read', 'passed', 'credit_card', 'Barclaycard', '4242'], [$read->status, $read->check_status, $read->kind, $read->bank, $read->account_last4]);
        // Payments and refunds in, spending, fees and the rest out: nothing marks them, so the words and the two balances decide.
        $this->assertSame([-4599, 30000, 1000, -6000, -1200, -320], array_column($read->lines, 'amount_pence'));
        $this->assertSame(0, StatementReads::unsure($read));
    }

    public function test_a_capital_one_like_statement_with_minus_signs_and_a_balance_in_credit(): void
    {
        $read = app(StatementReads::class)->prepare($this->statementDoc($this->capitalOneText(), 'capital-one-2024-04.pdf', 'bank_statement'), false);

        $this->assertSame(['read', 'passed', 'Capital One', '7788', 15000, -1250], [$read->status, $read->check_status, $read->bank, $read->account_last4, $read->opening_pence, $read->closing_pence]);
        $this->assertSame([-2340, 20000, -1099, 1500, -1811], array_column($read->lines, 'amount_pence'));
        $this->assertSame('previous balance £150.00 owed, new balance £12.50 in credit', StatementReads::balanceWords($read));
    }

    public function test_the_card_check_is_previous_owed_less_the_lines_equals_new_owed(): void
    {
        $lines = StatementTextParser::parse($this->amexText())->lines;
        $this->assertSame('passed', StatementCheck::run(51230, 59110, $lines, null, null, true)['status']);
        $this->assertSame([51230 * -1, 59110 * -1], StatementCheck::asBalances(51230, 59110, true));
        $this->assertSame([51230, 59110], StatementCheck::asBalances(51230, 59110, false));

        $off = StatementCheck::run(51230, 59210, $lines, null, null, true);
        $this->assertSame('failed', $off['status']);
        $this->assertStringContainsString('Previous balance £512.30 owed', $off['notes']);
        $this->assertStringContainsString('the statement’s new balance is £592.10 owed (£1.00 apart)', $off['notes']);
        $this->assertSame(['£5.00 owed', '£5.00 in credit', 'nothing owed'], [StatementCheck::owedWords(-500), StatementCheck::owedWords(500), StatementCheck::owedWords(0)]);
    }

    public function test_a_card_statement_that_doesnt_add_up_is_held_and_imported_only_into_quarantine(): void
    {
        // A line the text lost: the lines no longer add up from the previous balance to the new one.
        $text = str_replace("\n05 Apr 05 Apr PAYMENT RECEIVED - THANK YOU 200.00 CR", '', $this->amexText());
        $doc = $this->statementDoc($text, 'card-statement-2024-04.pdf', 'bank_statement');
        $read = app(StatementReads::class)->prepare($doc, false);
        $this->assertSame(['needs_ai', 'failed', 'credit_card'], [$read->status, $read->check_status, $read->kind]);
        $this->assertStringContainsString('Previous balance £512.30 owed', (string) $read->check_notes);
        $this->assertStringContainsString('the statement’s new balance is £591.10 owed', (string) $read->check_notes);
        $card = $this->card(['provider' => 'amex', 'last4' => '1005']);
        $this->assertFalse(app(StatementImport::class)->preview($read, $card)['ok'], 'not from the text alone');

        // Read with AI, it still doesn't add up: you can import it, held.
        $ai = new FakeAiClient;
        $this->app->instance(AiClient::class, $ai);
        Setting::put('anthropic_api_key', 'sk-ant-test');
        Setting::put('ai_extraction', 'manual');
        $ai->responses[] = FakeAiClient::json(['kind' => 'credit_card', 'bank' => 'American Express', 'account_last4' => '1005', 'currency' => 'GBP',
            'period_start' => '', 'period_end' => '', 'period_text' => '', 'opening' => null, 'closing' => null,
            'lines' => array_map(fn (array $l) => ['date' => $l['date'], 'date_text' => $l['date_text'], 'text' => $l['text'], 'amount_pence' => $l['amount_pence'], 'balance_pence' => null], $read->lines)]);
        $read = app(StatementReads::class)->prepare($doc->fresh(), true);
        $this->assertSame(['ai', 'partial', 'failed'], [$read->method, $read->status, $read->check_status]);
        $preview = app(StatementImport::class)->preview($read, $card);
        $this->assertTrue($preview['ok'], 'you can still import it, held');
        $batch = app(StatementImport::class)->commit($read, $card, [], $preview['plan_hash']);
        $this->assertSame('quarantined', $batch->status);
        $this->assertSame(0, StatementBalance::query()->count(), 'no balances from a statement that doesn’t add up');
    }

    public function test_unmarked_lines_that_the_balances_cannot_settle_are_left_for_you(): void
    {
        // No previous or new balance and nothing marks a credit: the words alone don't decide.
        $text = implode("\n", ['Barclaycard', 'Credit card statement', 'Card ending 4242', 'Statement period 1 April 2024 to 30 April 2024',
            'Credit limit £3,000.00', 'Date Description Amount', '03/04/2024 AMAZON.CO.UK 45.99', '10/04/2024 PAYMENT RECEIVED THANK YOU 300.00',
            '15/04/2024 EXAMPLE GARAGE 60.00']);
        $read = app(StatementReads::class)->prepare($this->statementDoc($text, 'barclaycard-2024-04.pdf', 'bank_statement'), false);

        $this->assertSame('credit_card', $read->kind);
        $this->assertSame(3, StatementReads::unsure($read));
        $this->assertStringContainsString('couldn’t find the previous and new balance', (string) $read->error.(string) $read->check_notes);
        $this->assertSame([-4599, 30000, -6000], array_column($read->lines, 'amount_pence'), 'the guess shown, for you to confirm');
    }

    public function test_a_card_statement_goes_only_into_a_card_account_and_a_bank_statement_only_into_a_bank_account(): void
    {
        $bank = $this->bank(['last4' => '1005']);
        $card = $this->card(['provider' => 'amex', 'last4' => '1005']);
        $this->card(['name' => 'Old card', 'is_active' => false]);
        $doc = $this->statementDoc($this->amexText(), 'card-statement-2024-04.pdf', 'bank_statement');
        $read = app(StatementReads::class)->prepare($doc, false);

        // Only card accounts are offered, and the American Express card ending 1005 is picked for you.
        $this->assertSame([$card->id], StatementAccount::eligible('credit_card')->pluck('id')->all());
        $candidates = StatementAccount::candidates($read);
        $this->assertSame([$card->id], array_column($candidates['list'], 'id'));
        $this->assertSame($card->id, $candidates['chosen']);
        $this->assertSame(StatementAccount::NOT_CARD, StatementAccount::refusal($bank, $read));
        $this->assertNull(StatementAccount::refusal($card, $read));

        $this->post('/imports/statements/'.$doc->id.'/account', ['account_id' => $bank->id])->assertSessionHas('error', StatementAccount::NOT_CARD);
        $this->assertSame(StatementAccount::NOT_CARD, app(StatementImport::class)->preview($read, $bank)['refusal']);
        try {
            app(StatementImport::class)->commit($read, $bank, [], 'x');
            $this->fail('a card statement can’t go into a bank account');
        } catch (\RuntimeException $e) {
            $this->assertSame(StatementAccount::NOT_CARD, $e->getMessage());
        }
        $this->post('/imports/statements/'.$doc->id.'/account/new', ['name' => 'Acme Business 2', 'kind' => 'bank', 'provider' => 'other'])
            ->assertSessionHas('error', 'This is a card statement, so the new account must be a credit card.');
        $this->assertSame(0, Account::query()->where('name', 'Acme Business 2')->count());

        // A bank statement the other way round.
        $bankRead = app(StatementReads::class)->prepare($this->statementDoc($this->aprilText(), kind: 'bank_statement'), false);
        $this->assertSame('bank', $bankRead->kind);
        $this->assertSame(StatementAccount::NOT_BANK, StatementAccount::refusal($card, $bankRead));
        $this->assertNotContains($card->id, array_column(StatementAccount::candidates($bankRead)['list'], 'id'));
    }

    public function test_new_account_adds_a_credit_card_for_a_card_statement(): void
    {
        $doc = $this->statementDoc($this->amexText(), 'card-statement-2024-04.pdf', 'bank_statement');
        app(StatementReads::class)->prepare($doc, false);

        $this->post('/imports/statements/'.$doc->id.'/account/new', ['name' => 'Acme Card', 'kind' => 'credit_card', 'provider' => 'amex', 'last4' => '1005'])
            ->assertSessionHas('success', 'Added Acme Card.');
        $card = Account::query()->where('name', 'Acme Card')->firstOrFail();
        $this->assertSame(['credit_card', 'amex', '1005'], [$card->kind, $card->provider, $card->last4]);
        $this->assertSame($card->id, $doc->statementRead->fresh()->account_id);

        $this->get('/imports/statements/'.$doc->id)->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->component('imports/statement', false)
            ->where('statement.kind', 'credit_card')->where('statement.check.status', 'passed')->where('statement.opening', 51230)
            ->where('statement.closing', 59110)->where('statement.lines.0.posted', '2024-04-01')->where('statement.lines.0.date', '2024-03-29')
            ->where('statement.counts.new', 6)->where('statement.refusal', null));
        $this->get('/imports')->assertInertia(fn (AssertableInertia $p) => $p->where('statements.list.0.kind', 'credit_card'));
    }

    public function test_import_stores_card_signs_both_dates_and_balances_owed_that_reconciler_accepts(): void
    {
        $card = $this->card(['provider' => 'amex', 'last4' => '1005']);
        $doc = $this->statementDoc($this->amexText(), 'card-statement-2024-04.pdf', 'bank_statement');
        $read = app(StatementReads::class)->prepare($doc, false);
        $hash = app(StatementImport::class)->preview($read, $card)['plan_hash'];

        $this->post('/imports/statements/'.$doc->id.'/import', ['account_id' => $card->id, 'plan_hash' => $hash])
            ->assertRedirect('/imports')->assertSessionHas('success', 'Imported 6 lines from card-statement-2024-04.pdf into Acme Card.');

        $rows = BankTransaction::query()->where('account_id', $card->id)->orderBy('posted_on')->orderBy('id')->get()
            ->map(fn (BankTransaction $t) => [$t->posted_on->format('Y-m-d'), $t->transaction_on?->format('Y-m-d'), (int) $t->amount_pence])->all();
        $this->assertSame([
            ['2024-04-01', '2024-03-29', -4599], ['2024-04-03', '2024-04-02', -1250], ['2024-04-05', '2024-04-04', -22150],
            ['2024-04-05', null, 20000], ['2024-04-21', '2024-04-20', 2150], ['2024-04-29', '2024-04-28', -2031],
        ], $rows);
        $this->assertSame('passed', ImportBatch::query()->value('balance_check'));

        // The previous balance on the day before the statement starts and the new one on its last day, both as owed.
        $this->assertSame([['2024-03-31', 51230], ['2024-04-30', 59110]], StatementBalance::query()->where('account_id', $card->id)->orderBy('as_of')->get()
            ->map(fn (StatementBalance $b) => [$b->as_of->format('Y-m-d'), (int) $b->balance_pence])->all());
        $this->assertSame(2, AuditEvent::query()->where('action', 'account.balance_added')->count());

        $check = Reconciler::account($card->fresh());
        $this->assertSame(['statement_balances', '2024-04-30', 59110, []], [$check['method'], $check['checked_to'], $check['balance_pence'], $check['gaps']]);

        // A wrong new balance would show as a gap: the convention matters.
        StatementBalance::query()->where('account_id', $card->id)->whereDate('as_of', '2024-04-30')->update(['balance_pence' => -59110]);
        $this->assertNotSame([], Reconciler::account($card->fresh())['gaps']);
    }

    public function test_the_next_card_statement_continues_from_the_last_and_reconciles(): void
    {
        $card = $this->card(['provider' => 'amex', 'last4' => '1005']);
        $april = app(StatementReads::class)->prepare($this->statementDoc($this->amexText(), 'card-statement-2024-04.pdf', 'bank_statement'), false);
        app(StatementImport::class)->commit($april, $card, [], app(StatementImport::class)->preview($april, $card)['plan_hash']);

        $may = implode("\n", ['American Express', 'Card number xxxx-xxxxxx-x1005', 'Statement period 1 May 2024 to 31 May 2024',
            'Previous balance £591.10', 'New balance £120.00', 'Minimum payment £5.00', 'Credit limit £5,000.00',
            '03 May 03 May PAYMENT RECEIVED - THANK YOU 591.10 CR', '10 May 11 May EXAMPLE SHOP 120.00']);
        $read = app(StatementReads::class)->prepare($this->statementDoc($may, 'card-statement-2024-05.pdf', 'bank_statement'), false);
        $this->assertSame('passed', $read->check_status);
        app(StatementImport::class)->commit($read, $card, [], app(StatementImport::class)->preview($read, $card)['plan_hash']);

        $check = Reconciler::account($card->fresh());
        $this->assertSame(['statement_balances', '2024-05-31', 12000, []], [$check['method'], $check['checked_to'], $check['balance_pence'], $check['gaps']]);
    }

    private function amexCsv(): string
    {
        $path = Storage::disk('local')->path('amex-2024-04.csv');
        @mkdir(dirname($path), 0777, true);
        // The card provider's export: dated when each was made, purchases positive and credits negative.
        file_put_contents($path, implode("\n", [
            'Date,Description,Amount,Extended Details,Appears On Your Statement As,Address,Town/City,Postcode,Country,Reference,Category',
            '29/03/2024,AMAZON MARKETPLACE,45.99,,AMAZON MARKETPLACE,,,,,\'AT1\',Shopping',
            '02/04/2024,TESCO STORES 3021,12.50,,TESCO STORES 3021,,LONDON,,,\'AT2\',Groceries',
            '04/04/2024,TRAINLINE.COM,221.50,,TRAINLINE.COM,,,,,\'AT3\',Travel',
            '05/04/2024,PAYMENT RECEIVED - THANK YOU,-200.00,,PAYMENT RECEIVED - THANK YOU,,,,,\'AT4\',',
            '20/04/2024,TRAINLINE.COM,-21.50,,TRAINLINE.COM,,,,,\'AT5\',Travel',
            '28/04/2024,AMAZON.COM,20.31,,AMAZON.COM,,SEATTLE,,UNITED STATES,\'AT6\',Shopping',
        ])."\n");

        return $path;
    }

    private function importCsv(Account $card): ImportBatch
    {
        $path = $this->amexCsv();
        $profile = ProfileDetector::detect(CsvReader::read($path)['headers'], 'credit_card');

        return app(Importer::class)->commit($card, $path, 'amex-2024-04.csv', $profile);
    }

    public function test_lines_already_imported_from_the_card_csv_are_recognised_on_either_date(): void
    {
        $card = $this->card(['provider' => 'amex', 'last4' => '1005']);
        $this->importCsv($card);
        $this->assertSame(-4599, (int) BankTransaction::query()->where('description', 'AMAZON MARKETPLACE')->value('amount_pence'), 'the CSV signs as the PDF’s');

        $read = app(StatementReads::class)->prepare($this->statementDoc($this->amexText(), 'card-statement-2024-04.pdf', 'bank_statement'), false);
        $preview = app(StatementImport::class)->preview($read, $card);
        // The CSV dates each line when it was made, the PDF when it went through as well: all six are the same lines.
        $this->assertSame(['new' => 0, 'same' => 6, 'maybe' => 0], array_intersect_key($preview['counts'], ['new' => 0, 'same' => 0, 'maybe' => 0]));
    }

    public function test_a_card_csv_after_the_pdf_skips_the_lines_the_pdf_brought(): void
    {
        $card = $this->card(['provider' => 'amex', 'last4' => '1005']);
        $read = app(StatementReads::class)->prepare($this->statementDoc($this->amexText(), 'card-statement-2024-04.pdf', 'bank_statement'), false);
        app(StatementImport::class)->commit($read, $card, [], app(StatementImport::class)->preview($read, $card)['plan_hash']);

        $batch = $this->importCsv($card);
        $this->assertSame([0, 6], [(int) $batch->imported_count, (int) $batch->duplicate_count]);
        $this->assertSame(6, BankTransaction::query()->where('account_id', $card->id)->count());
    }

    public function test_telegram_says_it_is_a_card_statement_with_owed_balances_and_imports_nothing(): void
    {
        $this->card(['provider' => 'amex', 'last4' => '1005']);
        Setting::put('telegram_bot_token', '123:abc');
        Setting::put('telegram_chat_id', '42');
        $pdf = $this->pdfOf($this->amexText());
        Http::fake([
            'api.telegram.org/file/*' => Http::response($pdf),
            'api.telegram.org/*' => function (Request $r) {
                if (str_ends_with($r->url(), '/getFile')) {
                    return Http::response(['ok' => true, 'result' => ['file_path' => 'documents/statement.pdf']]);
                }

                return Http::response(['ok' => true, 'result' => ['message_id' => ++$this->sent]]);
            },
        ]);
        Telegram::handle(['message' => ['message_id' => 7, 'chat' => ['id' => 42, 'type' => 'private'],
            'document' => ['file_id' => 'f1', 'file_name' => 'card-statement-2024-04.pdf', 'mime_type' => 'application/pdf']]],
            app(DocumentIntake::class), app(Assistant::class));

        $replies = collect(Http::recorded())->map(fn ($pair) => $pair[0])->filter(fn (Request $r) => str_ends_with($r->url(), '/sendMessage'))
            ->map(fn (Request $r) => (string) $r['text'])->values()->all();
        $this->assertSame(['This looks like a credit card statement for Acme Card (card ending 1005), 1–30 Apr 2024. 6 lines, 0 already in Expend, 6 new. '
            .'It adds up: previous balance £512.30 owed, new balance £591.10 owed. Nothing is imported until you press Import.'], $replies);
        $this->assertSame(0, BankTransaction::query()->count());
        $this->assertSame(0, ImportBatch::query()->count());
    }

    public function test_the_ai_reads_a_card_with_card_signs_and_every_line_grounded(): void
    {
        $ai = new FakeAiClient;
        $this->app->instance(AiClient::class, $ai);
        Setting::put('anthropic_api_key', 'sk-ant-test');
        Setting::put('ai_extraction', 'manual');
        // Dates with no year, and no period or month in its name: the text alone can't date the lines.
        $text = "Acme Card\nCredit card statement\nCard ending 4242\nPrevious balance £100.00\nNew balance £112.50\nMinimum payment £5.00\n"
            ."02 Apr 03 Apr EXAMPLE SHOP 32.50\n09 Apr 09 Apr PAYMENT THANK YOU 20.00 CR";
        $doc = $this->statementDoc($text, 'card.pdf', 'bank_statement');
        $this->assertSame('needs_ai', app(StatementReads::class)->prepare($doc, false)->status);

        $ai->responses[] = FakeAiClient::json([
            'kind' => 'credit_card', 'bank' => '', 'account_last4' => '4242', 'currency' => 'GBP', 'period_start' => '', 'period_end' => '', 'period_text' => '',
            'opening' => ['pence' => 10000, 'text' => 'Previous balance £100.00'], 'closing' => ['pence' => 11250, 'text' => 'New balance £112.50'],
            'lines' => [
                ['date' => '2024-04-02', 'date_text' => '02 Apr', 'text' => '02 Apr 03 Apr EXAMPLE SHOP 32.50', 'amount_pence' => -3250, 'balance_pence' => null],
                ['date' => '2024-04-09', 'date_text' => '09 Apr', 'text' => '09 Apr 09 Apr PAYMENT THANK YOU 20.00 CR', 'amount_pence' => 2000, 'balance_pence' => null],
                // Made up: not in the text, so not grounded.
                ['date' => '2024-04-10', 'date_text' => '10 Apr', 'text' => '10 Apr EXAMPLE HOTEL 80.00', 'amount_pence' => -8000, 'balance_pence' => null],
            ],
        ]);
        $read = app(StatementReads::class)->prepare($doc->fresh(), true);

        $this->assertSame(['ai', 'credit_card', '4242'], [$read->method, $read->kind, $read->account_last4]);
        $this->assertStringContainsString('credit card statement', $ai->requests[0]['system'] ?? json_encode($ai->requests[0]));
        $this->assertSame([true, true, false], array_column($read->lines, 'grounded'));
        $this->assertSame('2024-04-03', $read->lines[0]['posted'], 'the second date is the day it went through');
        $this->assertSame('EXAMPLE SHOP', StatementImport::lines($read)[0]->description());
        $this->assertSame(['partial', 'failed'], [$read->status, $read->check_status], 'held: a line wasn’t found in the text');

        // Without the made-up line it adds up from the previous balance to the new one.
        $ai->responses[] = FakeAiClient::json([
            'kind' => 'credit_card', 'bank' => '', 'account_last4' => '4242', 'currency' => 'GBP', 'period_start' => '', 'period_end' => '', 'period_text' => '',
            'opening' => ['pence' => 10000, 'text' => 'Previous balance £100.00'], 'closing' => ['pence' => 11250, 'text' => 'New balance £112.50'],
            'lines' => [
                ['date' => '2024-04-02', 'date_text' => '02 Apr', 'text' => '02 Apr 03 Apr EXAMPLE SHOP 32.50', 'amount_pence' => -3250, 'balance_pence' => null],
                ['date' => '2024-04-09', 'date_text' => '09 Apr', 'text' => '09 Apr 09 Apr PAYMENT THANK YOU 20.00 CR', 'amount_pence' => 2000, 'balance_pence' => null],
            ],
        ]);
        $read = app(StatementReads::class)->readWithAi($read->fresh());
        $this->assertSame(['read', 'passed'], [$read->status, $read->check_status]);
        $this->assertSame([-3250, 2000], array_column($read->lines, 'amount_pence'));
    }
}
