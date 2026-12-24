<?php

namespace Tests\Feature\Statements;

use App\Domain\Ai\AiClient;
use App\Domain\Import\CsvReader;
use App\Domain\Import\Importer;
use App\Domain\Import\ProfileDetector;
use App\Domain\Ledger\Reconciler;
use App\Domain\Statements\SourceOverlap;
use App\Domain\Statements\StatementAccount;
use App\Domain\Statements\StatementImport;
use App\Domain\Statements\StatementReads;
use App\Domain\Statements\StatementSpotter;
use App\Domain\Statements\StatementTextParser;
use App\Http\Controllers\ImportController;
use App\Jobs\ReadStatement;
use App\Models\Account;
use App\Models\AuditEvent;
use App\Models\BankTransaction;
use App\Models\Document;
use App\Models\ImportBatch;
use App\Models\Setting;
use App\Models\StatementRead;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Tests\Support\FakeAiClient;
use Tests\Support\MakesStatements;
use Tests\TestCase;

/**
 * Card statements from PDF, after review: a misread line can't make a card add up the wrong way round, the day a line
 * went through is the later of its two dates, a bank statement isn't read as a card (nor a card as a bank) and you can
 * say which it is, and card statements refused before are read again. Made-up statements for Alex Smith only.
 */
class StatementCardFixesTest extends TestCase
{
    use MakesStatements;
    use RefreshDatabase;

    private const OLD_CARD = 'Card statements can’t be imported from PDF yet. Import the CSV from your card provider.';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Setting::put('ai_extraction', 'off');
        $this->actingAs(User::factory()->create());
    }

    private function read(string $text, string $name = 'card-statement-2024-04.pdf'): StatementRead
    {
        return app(StatementReads::class)->prepare($this->statementDoc($text, $name, 'bank_statement'), false);
    }

    /** @param list<string> $lines */
    private function barclaycard(string $previous, string $new, array $lines, array $more = []): string
    {
        return implode("\n", ['Barclaycard', 'Credit card statement', 'Alex Smith', 'Card ending 4242', ...$more, 'Statement period 1 April 2024 to 30 April 2024',
            'Previous balance £'.$previous, 'New balance £'.$new, 'Credit limit £3,000.00', 'Minimum payment £5.00', 'Date Description Debits Credits', ...$lines]);
    }

    /** A card provider's CSV export (purchases positive) with these rows, imported into the card. */
    private function csvInto(Account $card, string ...$rows): ImportBatch
    {
        $path = Storage::disk('local')->path('card-'.sha1(implode($rows)).'.csv');
        @mkdir(dirname($path), 0777, true);
        file_put_contents($path, "Date,Description,Amount,Extended Details,Appears On Your Statement As,Address,Town/City,Postcode,Country,Reference,Category\n".implode("\n", $rows)."\n");

        return app(Importer::class)->commit($card, $path, basename($path), ProfileDetector::detect(CsvReader::read($path)['headers'], 'credit_card'));
    }

    private function aiOn(): FakeAiClient
    {
        $ai = new FakeAiClient;
        $this->app->instance(AiClient::class, $ai);
        Setting::put('anthropic_api_key', 'sk-ant-test');
        Setting::put('ai_extraction', 'manual');

        return $ai;
    }

    public function test_a_foreign_amount_on_the_line_under_a_card_line_is_its_words_not_a_line_of_its_own(): void
    {
        // Before: "US DOLLAR 25.00" became a £25.00 payment and the balances flipped the refund to spending to make it add up.
        $read = $this->read($this->barclaycard('100.00', '114.50', ['03/04/2024 AMAZON.COM 20.00', 'US DOLLAR 25.00',
            '12/04/2024 REFUND EXAMPLE SHOP 12.50', '20/04/2024 COFFEE CO 7.00']));

        $this->assertSame(['read', 'passed'], [$read->status, $read->check_status]);
        $this->assertSame([-2000, 1250, -700], array_column($read->lines, 'amount_pence'));
        $this->assertSame('AMAZON.COM US DOLLAR 25.00', $read->lines[0]['description']);

        // The American Express-like layout with its foreign amount under the line: still six lines, all found in its text.
        $split = $this->read(str_replace('28 Apr 29 Apr AMAZON.COM SEATTLE USD 25.00 20.31', "28 Apr 29 Apr AMAZON.COM SEATTLE 20.31\nUNITED STATES DOLLAR 25.00", $this->amexText()));
        $this->assertSame(['read', 'passed', 6], [$split->status, $split->check_status, count($split->lines)]);
        $this->assertSame([-2031, 'AMAZON.COM SEATTLE UNITED STATES DOLLAR 25.00', true], [$split->lines[5]['amount_pence'], $split->lines[5]['description'], $split->lines[5]['grounded']]);

        // Printed on its own line, the foreign amount stays in the words.
        $this->assertSame('AMAZON.COM SEATTLE USD 25.00', $this->read($this->amexText(), 'card-b-2024-04.pdf')->lines[5]['description']);
    }

    public function test_a_fee_printed_under_a_card_line_is_a_line_with_that_lines_dates_and_is_found_in_the_text(): void
    {
        $text = str_replace(['28 Apr 29 Apr AMAZON.COM SEATTLE USD 25.00 20.31', 'New transactions £300.30', 'New balance £591.10'],
            ["28 Apr 29 Apr AMAZON.COM SEATTLE USD 25.00 20.31\nNON-STERLING TRANSACTION FEE 0.56", 'New transactions £300.86', 'New balance £591.66'], $this->amexText());
        $read = $this->read($text);

        $this->assertSame(['read', 'passed', 7], [$read->status, $read->check_status, count($read->lines)]);
        $fee = $read->lines[6];
        $this->assertSame(['2024-04-28', '2024-04-29', -56, true], [$fee['date'], $fee['posted'], $fee['amount_pence'], $fee['grounded']]);
    }

    public function test_card_signs_only_the_balances_give_are_a_suggestion_for_you_not_a_decision(): void
    {
        // Nothing marks a credit and the words say all spending, which doesn't add up. Only one way does (the garage
        // money in), but with one sum to go on a misread line could make that so: you say, with that as a suggestion.
        $read = $this->read($this->barclaycard('100.00', '114.50', ['03/04/2024 AMAZON.CO.UK 20.00', '05/04/2024 EXAMPLE GARAGE 25.00',
            '12/04/2024 EXAMPLE SHOP 12.50', '20/04/2024 COFFEE CO 7.00']));

        $this->assertSame(['needs_ai', 4, 'direction'], [$read->status, StatementReads::unsure($read), StatementReads::needs($read)]);
        $this->assertStringContainsString('The balances suggest one way: check it before you use it.', (string) $read->error);
        $this->assertSame([-2000, -2500, -1250, -700], array_column($read->lines, 'amount_pence'), 'shown as the words say until you choose');
        $this->assertSame([0 => 'out', 1 => 'in', 2 => 'out', 3 => 'out'], StatementReads::suggestions($read));

        // Use this on each, and it's read.
        $keys = StatementReads::keys(StatementImport::lines($read));
        foreach (StatementReads::suggestions($read) as $i => $way) {
            $read = app(StatementReads::class)->setDirection($read, $keys[$i], $way, true);
        }
        $this->assertSame(['read', 'passed'], [$read->status, $read->check_status]);
        $this->assertSame([-2000, 2500, -1250, -700], array_column($read->lines, 'amount_pence'));

        // Where the statement prints its totals and they agree, the balances settle it.
        $totals = $this->read(str_replace('Credit limit £3,000.00', "Credit limit £3,000.00\nPayments and credits £25.00\nTotal new spending £39.50",
            $this->barclaycard('100.00', '114.50', ['03/04/2024 AMAZON.CO.UK 20.00', '05/04/2024 EXAMPLE GARAGE 25.00', '12/04/2024 EXAMPLE SHOP 12.50', '20/04/2024 COFFEE CO 7.00'])), 'card-c-2024-04.pdf');
        $this->assertSame(['read', [-2000, 2500, -1250, -700]], [$totals->status, array_column($totals->lines, 'amount_pence')]);
    }

    public function test_a_card_suggestion_uses_the_line_you_set(): void
    {
        // Two ways add up (£40 in, or £10 and £30 in) until you say the £10 was spending: then only the £40 is in.
        $read = $this->read($this->barclaycard('100.00', '120.00', ['03/04/2024 EXAMPLE ONE 10.00', '05/04/2024 EXAMPLE TWO 20.00',
            '12/04/2024 EXAMPLE THREE 30.00', '20/04/2024 EXAMPLE FOUR 40.00']));
        $this->assertSame([4, []], [StatementReads::unsure($read), StatementReads::suggestions($read)]);

        $read = app(StatementReads::class)->setDirection($read, StatementReads::keys(StatementImport::lines($read))[0], 'out');
        $this->assertSame([1 => 'out', 2 => 'out', 3 => 'in'], StatementReads::suggestions($read));
    }

    public function test_the_later_of_a_card_lines_two_dates_is_the_day_it_went_through_whichever_is_printed_first(): void
    {
        $text = implode("\n", ['American Express', 'Card number xxxx-xxxxxx-x1005', 'Statement period 1 April 2024 to 30 April 2024',
            'Previous balance £100.00', 'New balance £145.99', 'Minimum payment £5.00', 'Credit limit £5,000.00',
            'Received by us Transaction date Details Amount', '01 Apr 29 Mar AMAZON MARKETPLACE 45.99', '10 Apr 09 Apr PAYMENT THANK YOU 20.00 CR',
            '15 Apr 14 Apr SHELL FUEL 20.00']);
        $read = $this->read($text);
        $this->assertSame(['read', 'passed'], [$read->status, $read->check_status]);
        $this->assertSame([['2024-03-29', '2024-04-01', -4599], ['2024-04-09', '2024-04-10', 2000], ['2024-04-14', '2024-04-15', -2000]],
            array_map(fn (array $l) => [$l['date'], $l['posted'], $l['amount_pence']], $read->lines));
        $this->assertSame('AMAZON MARKETPLACE', $read->lines[0]['description']);

        $card = $this->card(['provider' => 'amex', 'last4' => '1005']);
        app(StatementImport::class)->commit($read, $card, [], app(StatementImport::class)->preview($read, $card)['plan_hash']);
        $this->assertSame([['2024-04-01', '2024-03-29']], BankTransaction::query()->where('amount_pence', -4599)->get()
            ->map(fn (BankTransaction $t) => [$t->posted_on->format('Y-m-d'), $t->transaction_on?->format('Y-m-d')])->all());
        $this->assertSame([], Reconciler::account($card->fresh())['gaps']);
    }

    public function test_a_bank_statement_is_not_read_as_a_card_for_a_card_payment_on_one_of_its_lines(): void
    {
        // Its sort code under the words "Sort code" (a table), and a payment to a card on one of its lines.
        $text = implode("\n", ['Acme Bank', 'Business Current Account statement', 'Alex Smith', 'Sort code Account number', '01-02-03 87654321',
            'Statement period 1 April 2024 to 30 April 2024', 'Opening balance £1,000.00', 'Closing balance £1,129.00', 'Date Description Paid out Paid in Balance',
            '02 Apr 2024 CLIENT LTD INVOICE 500.00', '05 Apr 2024 BARCLAYCARD MINIMUM PAYMENT -25.00', '10 Apr 2024 TESCO -46.00', '20 Apr 2024 RENT -300.00']);
        $read = $this->read($text, 'monthly-statement-2024-04.pdf');
        $this->assertSame(['bank', '01-02-03', 'read'], [$read->kind, $read->sort_code, $read->status]);
        $this->assertSame([50000, -2500, -4600, -30000], array_column($read->lines, 'amount_pence'));

        // A sort code printed with spaces, and the card words only on a line: a bank statement either way.
        $line = "\n06 Apr 2024 DD BARCLAYCARD MINIMUM PAYMENT 25.00 1,237.80";
        $spaced = StatementTextParser::parse(str_replace('Sort code 01-02-03', 'Sort code 01 - 02 - 03', $this->aprilText()).$line);
        $this->assertSame([false, '01-02-03'], [$spaced->card, $spaced->sortCode]);
        $none = StatementTextParser::parse(str_replace("Sort code 01-02-03 Account number 87654321\n", '', $this->aprilText()).$line);
        $this->assertSame([false, null], [$none->card, $none->sortCode]);
    }

    public function test_a_card_statement_with_a_pay_by_bank_transfer_slip_is_still_a_card_statement(): void
    {
        $lines = ['03/04/2024 AMAZON.CO.UK 45.99', '10/04/2024 PAYMENT RECEIVED THANK YOU 20.00 CR', '15/04/2024 SHELL FUEL 20.00'];
        foreach ([['To pay by bank transfer use sort code 20-00-00 account number 12345678'], ['Paying by bank transfer', 'Sort code 20-00-00', 'Account number 12345678']] as $n => $slip) {
            $text = $this->barclaycard('300.00', '345.99', $lines).("\n".implode("\n", $slip));
            $this->assertTrue(StatementSpotter::looksLikeCard($text), 'spotted as a card statement');
            $read = $this->read($text, "barclaycard-{$n}-2024-04.pdf");
            $this->assertSame(['credit_card', '4242', null, 'read', 'passed'], [$read->kind, $read->account_last4, $read->sort_code, $read->status, $read->check_status]);
            $this->assertSame([-4599, 2000, -2000], array_column($read->lines, 'amount_pence'));
        }
    }

    public function test_an_american_express_charge_card_with_no_limit_or_minimum_is_a_card_statement(): void
    {
        $text = str_replace(['Business Gold Card statement', "Minimum payment £25.00\n", 'Payment due date 25 May 2024', "Credit limit £5,000.00\n"],
            ['Business Platinum Card', '', 'Please pay by 25 May 2024', ''], $this->amexText());
        $this->assertTrue(StatementSpotter::looks($this->statementDoc($text, 'platinum.pdf')));
        $read = $this->read($text);

        $this->assertSame(['credit_card', 'read', 'passed', 51230, 59110], [$read->kind, $read->status, $read->check_status, $read->opening_pence, $read->closing_pence]);
        $this->assertSame([-4599, -1250, -22150, 20000, 2150, -2031], array_column($read->lines, 'amount_pence'));
        $this->assertSame(StatementAccount::NOT_CARD, StatementAccount::refusal($this->bank(), $read));
    }

    public function test_a_suppliers_account_statement_with_a_credit_limit_is_not_spotted_as_a_card_statement(): void
    {
        $text = implode("\n", ['Example Builders Merchants Ltd', 'Account statement', 'Alex Smith', 'Credit limit £2,000.00', 'Terms: 30 days',
            'Previous balance £120.00', 'New balance £245.00', '02/04/2024 INV-10231 TIMBER 80.00', '09/04/2024 INV-10240 SCREWS 45.00',
            '15/04/2024 PAYMENT RECEIVED 120.00', '22/04/2024 INV-10251 CEMENT 120.00']);

        $this->assertFalse(StatementTextParser::isCard($text));
        $this->assertFalse(StatementSpotter::looksLikeCard($text));
        $this->assertFalse(StatementSpotter::looks($this->statementDoc($text, 'builders.pdf')));
    }

    public function test_you_can_say_it_is_a_card_statement_or_a_bank_statement_and_it_is_read_again_as_that(): void
    {
        // A card statement that prints a sort code of its own: read as a bank statement, nothing picked, and you're asked.
        $text = $this->barclaycard('300.00', '345.99', ['03/04/2024 AMAZON.CO.UK 45.99', '10/04/2024 PAYMENT RECEIVED THANK YOU 20.00 CR', '15/04/2024 SHELL FUEL 20.00'],
            ['Sort code 20-00-00 Account number 12345678']);
        $this->bank(['last4' => '5678']);
        $card = $this->card(['provider' => 'other', 'last4' => '4242']);
        $doc = $this->statementDoc($text, 'barclaycard-2024-04.pdf', 'bank_statement');
        $read = app(StatementReads::class)->prepare($doc, false);
        $this->assertSame(['bank', '5678'], [$read->kind, $read->account_last4]);
        $this->assertTrue(StatementAccount::kindInDoubt($read));
        $this->assertNull(StatementAccount::candidates($read)['chosen'], 'nothing picked while its words say card and bank both');
        $this->assertContains('It reads like a card statement, but has a bank’s sort code. Check it’s a bank statement, or press This is a card statement.',
            app(StatementImport::class)->preview($read, null)['warnings']);

        $this->post('/imports/statements/'.$doc->id.'/kind', ['kind' => 'credit_card'])->assertSessionHas('success', 'Read again as a card statement. Read 3 lines. Check them, then press Import.');
        $read = $read->fresh();
        $this->assertSame(['credit_card', 'credit_card', '4242', 'read'], [$read->kind, $read->kind_chosen, $read->account_last4, $read->status]);
        $this->assertSame([-4599, 2000, -2000], array_column($read->lines, 'amount_pence'));
        $this->assertSame($card->id, StatementAccount::candidates($read)['chosen']);
        $audit = AuditEvent::query()->where('action', 'statement.kind_set')->sole();
        $this->assertSame([['kind' => 'bank'], ['kind' => 'credit_card', 'kind_chosen' => 'credit_card'], 'you', 'You said it’s a card statement'],
            [array_intersect_key($audit->before, ['kind' => 0]), array_intersect_key($audit->after, ['kind' => 0, 'kind_chosen' => 0]), $audit->actor, $audit->reason]);

        // Kept through a later read, an AI read that says bank included.
        $this->assertSame('credit_card', app(StatementReads::class)->prepare($doc->fresh(), false)->kind);
        $ai = $this->aiOn();
        $ai->responses[] = FakeAiClient::json(['kind' => 'bank', 'bank' => '', 'account_last4' => '', 'currency' => 'GBP', 'period_start' => '', 'period_end' => '', 'period_text' => '',
            'opening' => null, 'closing' => null, 'lines' => array_map(fn (array $l) => ['date' => $l['date'], 'date_text' => $l['date_text'], 'text' => $l['text'],
                'amount_pence' => $l['amount_pence'], 'balance_pence' => null], $read->lines)]);
        $this->assertSame(['ai', 'credit_card'], [($r = app(StatementReads::class)->readWithAi($read->fresh()))->method, $r->kind]);

        // And back the other way; refused once it's imported.
        $this->post('/imports/statements/'.$doc->id.'/kind', ['kind' => 'bank'])->assertSessionHas('success');
        $this->assertSame(['bank', 'bank', null], [($b = $read->fresh())->kind, $b->kind_chosen, StatementAccount::kindInDoubt($b) ? 'doubt' : null]);
        $this->post('/imports/statements/'.$doc->id.'/kind', ['kind' => 'credit_card']);
        $read = $read->fresh();
        app(StatementImport::class)->commit($read, $card, [], app(StatementImport::class)->preview($read, $card)['plan_hash']);
        $this->post('/imports/statements/'.$doc->id.'/kind', ['kind' => 'bank'])
            ->assertSessionHas('error', 'Lines from this statement are imported. Undo the import on the Imports page first, then change it.');
        $this->post('/imports/statements/'.$doc->id.'/kind', ['kind' => 'savings'])->assertSessionHasErrors('kind');
    }

    public function test_a_card_balance_in_credit_in_words_is_in_credit(): void
    {
        $read = $this->read(str_replace('New balance -£12.50', 'New balance £12.50 in credit', $this->capitalOneText()), 'capital-one-2024-04.pdf');

        $this->assertSame(['read', 'passed', 15000, -1250], [$read->status, $read->check_status, $read->opening_pence, $read->closing_pence]);
    }

    public function test_a_bank_line_with_a_two_digit_year_before_a_month_word_keeps_its_words(): void
    {
        $text = implode("\n", ['Acme Bank', 'Sort code 01-02-03 Account number 87654321', 'Statement period 1 April 2024 to 30 April 2024',
            'Opening balance £1,000.00', 'Closing balance £958.00', '02 Apr 24 MAY AND CO 12.00 988.00', '05 Apr 24 JUNE PLUMBING 30.00 958.00']);
        $p = StatementTextParser::parse($text);

        $this->assertSame(['MAY AND CO', 'JUNE PLUMBING'], array_map(fn ($l) => $l->description(), $p->lines));
        $this->assertSame(['2024-04-02', '2024-04-05'], array_map(fn ($l) => $l->date->format('Y-m-d'), $p->lines));
    }

    public function test_a_card_line_already_in_another_account_is_counted_on_the_day_it_went_through(): void
    {
        $other = $this->card(['name' => 'Old Amex', 'last4' => '9999']);
        $read = $this->read($this->amexText());
        // Already in the old card from its CSV, dated the day it went through (29 April; made on the 28th).
        $this->csvInto($other, '29/04/2024,AMAZON.COM,20.31,,AMAZON.COM,,SEATTLE,,UNITED STATES,\'AT6\',Shopping');

        $this->assertSame([$other->id => 1], SourceOverlap::sameIn([$other->id], StatementImport::lines($read)));
    }

    public function test_the_gap_between_card_statements_says_in_credit_not_minus_owed(): void
    {
        $this->read($this->capitalOneText(), 'capital-one-2024-04.pdf');
        $this->read(implode("\n", ['Capital One', 'Your credit card statement', 'Account number ending in 7788', 'Statement period 30 April 2024 to 29 May 2024',
            'Previous balance £5.00', 'New balance £15.00', 'Credit limit £1,250.00', '02 MAY 2024 EXAMPLE SHOP 10.00']), 'capital-one-2024-05.pdf');

        $this->assertContains('The statement to 29 Apr 2024 ends with £12.50 in credit, but the next starts with £5.00 owed (card ending 7788).', ImportController::statements()['gaps']);
    }

    public function test_a_card_statement_refused_before_is_read_again_from_its_text_not_sent_for_an_ai_read(): void
    {
        $ai = $this->aiOn();
        $doc = $this->statementDoc($this->amexText(), 'card-statement-2024-04.pdf', 'bank_statement');
        // As the reader before card statements could be read left it: refused, from the text, by reader 2.
        $old = StatementRead::query()->create(['document_id' => $doc->id, 'method' => 'text', 'status' => 'failed', 'lines' => [], 'error' => self::OLD_CARD,
            'text_sha' => hash('sha256', "reader 2\n".$doc->text)]);
        $this->assertTrue(StatementReads::stale($old));

        $this->post('/imports/statements/read-all')->assertSessionHas('error', 'No statements need reading. Open one to read it again with AI.');
        $this->assertSame([], $ai->requests, 'no AI read for a statement its text reads');
        $this->assertSame(['credit_card', 'read', 'text'], [($r = $old->fresh())->kind, $r->status, $r->method]);

        // The same through the page, the worker and the Read with AI press.
        foreach (['page', 'job', 'press'] as $way) {
            $old->refresh()->update(['kind' => 'bank', 'status' => 'failed', 'error' => self::OLD_CARD, 'lines' => [], 'text_sha' => hash('sha256', "reader 2\n".$doc->text)]);
            match ($way) {
                'page' => $this->get('/imports/statements/'.$doc->id)->assertInertia(fn (AssertableInertia $p) => $p->where('statement.kind', 'credit_card')->where('statement.needs', 'account')),
                'job' => (new ReadStatement($doc->id))->handle(app(StatementReads::class)),
                'press' => $this->post('/imports/statements/'.$doc->id.'/read')->assertSessionHas('success'),
            };
            $this->assertSame(['credit_card', 'read'], [($r = $old->fresh())->kind, $r->status], $way);
        }
        $this->assertSame([], $ai->requests);
    }

    public function test_the_migration_puts_old_card_refusals_back_on_the_list_to_read_again(): void
    {
        $doc = $this->statementDoc($this->amexText(), 'card-statement-2024-04.pdf', 'bank_statement');
        $old = StatementRead::query()->create(['document_id' => $doc->id, 'method' => 'ai', 'status' => 'failed', 'lines' => [], 'error' => self::OLD_CARD,
            'text_sha' => hash('sha256', (string) $doc->text), 'hidden_at' => now()]);
        $other = StatementRead::query()->create(['document_id' => $this->statementDoc('scan', 'scan.pdf')->id, 'method' => 'text', 'status' => 'failed',
            'lines' => [], 'error' => StatementReads::SCAN, 'hidden_at' => now()]);
        $this->assertTrue(StatementReads::aiFailed($old));

        $migration = require database_path('migrations/2026_12_27_000001_add_kind_to_statement_reads.php');
        $this->assertSame(1, $migration::readOldCardsAgain());
        $this->assertSame([null, true], [$old->fresh()->hidden_at, StatementReads::stale($old->fresh())]);
        $this->assertNotNull($other->fresh()->hidden_at, 'another refusal stays as you left it');

        $this->artisan('ledger:find-statements')->assertSuccessful();
        $this->assertSame(['credit_card', 'read', 6], [($r = $old->fresh())->kind, $r->status, count($r->lines)]);
        $this->assertContains($doc->id, StatementReads::waiting()->pluck('id')->all());
    }

    public function test_a_card_line_made_weeks_before_the_period_that_went_through_in_it_is_one_of_its_lines(): void
    {
        $text = str_replace(['04 Apr 05 Apr TRAINLINE.COM 221.50', 'New transactions £300.30', 'New balance £591.10'],
            ["04 Apr 05 Apr TRAINLINE.COM 221.50\n10 Mar 02 Apr EXAMPLE HOTEL 50.00", 'New transactions £350.30', 'New balance £641.10'], $this->amexText());
        $read = $this->read($text);

        $this->assertSame(['read', 'passed', 7], [$read->status, $read->check_status, count($read->lines)]);
        $this->assertSame(['2024-03-10', '2024-04-02', -5000, true], [$read->lines[3]['date'], $read->lines[3]['posted'], $read->lines[3]['amount_pence'], $read->lines[3]['grounded']]);
    }

    public function test_without_a_printed_period_a_card_statement_runs_to_the_last_day_a_line_went_through(): void
    {
        $read = $this->read(str_replace("Statement period 1 April 2024 to 30 April 2024\n", '', $this->amexText()));
        $this->assertSame(['read', '2024-03-29', '2024-04-29'], [$read->status, $read->period_start->format('Y-m-d'), $read->period_end->format('Y-m-d')]);

        $card = $this->card(['provider' => 'amex', 'last4' => '1005']);
        app(StatementImport::class)->commit($read, $card, [], app(StatementImport::class)->preview($read, $card)['plan_hash']);
        $this->assertSame([], Reconciler::account($card->fresh())['gaps']);
    }

    public function test_a_card_statement_with_a_column_of_what_is_owed_reads_its_amounts(): void
    {
        $text = implode("\n", ['Barclaycard', 'Credit card statement', 'Card ending 4242', 'Statement period 1 April 2024 to 30 April 2024',
            'Previous balance £300.00', 'New balance £150.00', 'Credit limit £3,000.00', 'Date Description Amount Balance',
            '03/04/2024 EXAMPLE SHOP 50.00 350.00', '10/04/2024 PAYMENT RECEIVED THANK YOU 200.00 150.00']);
        $read = $this->read($text);

        $this->assertSame(['read', 'passed'], [$read->status, $read->check_status]);
        $this->assertSame([[-5000, null, 'EXAMPLE SHOP'], [20000, null, 'PAYMENT RECEIVED THANK YOU']],
            array_map(fn (array $l) => [$l['amount_pence'], $l['balance_pence'], $l['description']], $read->lines));
    }

    public function test_a_dated_card_line_with_balance_words_in_it_is_a_transaction(): void
    {
        $read = $this->read($this->barclaycard('500.00', '20.00', ['01/04/2024 PREVIOUS BALANCE 500.00', '03/04/2024 EXAMPLE SHOP 20.00',
            '10/04/2024 DIRECT DEBIT FULL STATEMENT BALANCE 500.00 CR']));

        $this->assertSame(['read', 'passed'], [$read->status, $read->check_status]);
        $this->assertSame([-2000, 50000], array_column($read->lines, 'amount_pence'));
    }

    public function test_a_card_csv_dated_when_each_was_made_skips_a_pdf_line_that_went_through_weeks_later(): void
    {
        $card = $this->card(['provider' => 'amex', 'last4' => '1005']);
        $read = $this->read(str_replace(['04 Apr 05 Apr TRAINLINE.COM 221.50', 'New transactions £300.30', 'New balance £591.10'],
            ["04 Apr 05 Apr TRAINLINE.COM 221.50\n10 Mar 02 Apr EXAMPLE HOTEL 50.00", 'New transactions £350.30', 'New balance £641.10'], $this->amexText()));
        app(StatementImport::class)->commit($read, $card, [], app(StatementImport::class)->preview($read, $card)['plan_hash']);

        $batch = $this->csvInto($card, "10/03/2024,EXAMPLE HOTEL,50.00,,EXAMPLE HOTEL,,,,,'AT9',Travel");

        $this->assertSame([0, 1], [(int) $batch->imported_count, (int) $batch->duplicate_count]);
        $this->assertSame(1, BankTransaction::query()->where('account_id', $card->id)->where('amount_pence', -5000)->count());
    }

    public function test_a_held_card_statement_accepted_later_pairs_its_line_with_one_made_that_day(): void
    {
        $ai = $this->aiOn();
        $card = $this->card(['provider' => 'amex', 'last4' => '1005']);
        $text = str_replace(['04 Apr 05 Apr TRAINLINE.COM 221.50', 'New transactions £300.30', 'New balance £591.10'],
            ["04 Apr 05 Apr TRAINLINE.COM 221.50\n10 Mar 02 Apr EXAMPLE HOTEL 50.00", 'New transactions £350.30', 'New balance £641.10'], $this->amexText());
        $doc = $this->statementDoc($text, 'card-statement-2024-04.pdf', 'bank_statement');
        $read = app(StatementReads::class)->prepare($doc, false);
        // Read with AI, with a made-up line: held.
        $ai->responses[] = FakeAiClient::json(['kind' => 'credit_card', 'bank' => '', 'account_last4' => '', 'currency' => 'GBP', 'period_start' => '', 'period_end' => '', 'period_text' => '',
            'opening' => null, 'closing' => null, 'lines' => [...array_map(fn (array $l) => ['date' => $l['date'], 'date_text' => $l['date_text'], 'text' => $l['text'],
                'amount_pence' => $l['amount_pence'], 'balance_pence' => null], $read->lines),
                ['date' => '2024-04-11', 'date_text' => '11 Apr', 'text' => '11 Apr EXAMPLE CAFE 4.00', 'amount_pence' => -400, 'balance_pence' => null]]]);
        $read = app(StatementReads::class)->readWithAi($read->fresh());
        $batch = app(StatementImport::class)->commit($read, $card, [], app(StatementImport::class)->preview($read, $card)['plan_hash']);
        $this->assertSame('quarantined', $batch->status);

        // While it's held, the hotel comes in from the card's CSV, dated the day it was made.
        $this->csvInto($card, "10/03/2024,EXAMPLE HOTEL,50.00,,EXAMPLE HOTEL,,,,,'AT9',Travel");

        app(Importer::class)->accept($batch->fresh(), 'Checked against the paper statement');
        $this->assertSame(1, BankTransaction::query()->where('account_id', $card->id)->where('amount_pence', -5000)->count(), 'the hotel counts once');
    }

    public function test_an_ai_line_given_the_wrong_year_gets_both_its_dates_from_the_period(): void
    {
        $ai = $this->aiOn();
        $text = "Acme Card\nCredit card statement\nCard ending 4242\nStatement period 15 December 2024 to 14 January 2025\nPrevious balance £100.00\nNew balance £132.50\n"
            ."Minimum payment £5.00\n30 Dec 02 Jan EXAMPLE SHOP 32.50";
        $doc = $this->statementDoc($text, 'card.pdf', 'bank_statement');
        $read = app(StatementReads::class)->prepare($doc, false);
        $ai->responses[] = FakeAiClient::json(['kind' => 'credit_card', 'bank' => '', 'account_last4' => '4242', 'currency' => 'GBP', 'period_start' => '', 'period_end' => '', 'period_text' => '',
            'opening' => null, 'closing' => null, 'lines' => [['date' => '2025-12-30', 'date_text' => '30 Dec', 'text' => '30 Dec 02 Jan EXAMPLE SHOP 32.50', 'amount_pence' => -3250, 'balance_pence' => null]]]);
        $read = app(StatementReads::class)->readWithAi($read->fresh());

        $this->assertSame(['2024-12-30', '2025-01-02'], [$read->lines[0]['date'], $read->lines[0]['posted']]);
    }

    public function test_the_read_is_audited_with_its_kind_and_the_document_page_says_card(): void
    {
        $read = $this->read($this->amexText());
        $this->assertSame('credit_card', AuditEvent::query()->where('action', 'statement.read')->latest('id')->first()->after['kind']);

        $this->get('/documents/'.$read->document_id)->assertInertia(fn (AssertableInertia $p) => $p->where('statement.kind', 'credit_card'));
        $this->assertSame('card', Document::query()->find($read->document_id)->statementRead->isCard() ? 'card' : 'bank');
    }
}
