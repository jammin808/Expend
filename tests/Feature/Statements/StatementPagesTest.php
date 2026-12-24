<?php

namespace Tests\Feature\Statements;

use App\Domain\Ai\AiClient;
use App\Domain\Ai\Assistant;
use App\Domain\Documents\DocumentIntake;
use App\Domain\Quick\QuickEntries;
use App\Domain\Statements\StatementAccount;
use App\Domain\Statements\StatementAiReader;
use App\Domain\Statements\StatementImport;
use App\Domain\Statements\StatementReads;
use App\Domain\Telegram\Telegram;
use App\Domain\Todo\Dismissals;
use App\Domain\Todo\TodoList;
use App\Http\Controllers\ImportController;
use App\Jobs\ReadStatement;
use App\Models\Account;
use App\Models\BankTransaction;
use App\Models\Document;
use App\Models\ImportBatch;
use App\Models\Setting;
use App\Models\StatementRead;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Tests\Support\FakeAiClient;
use Tests\Support\MakesStatements;
use Tests\TestCase;

/** The Imports page, a statement's page, the to-do list and Telegram: preview, then one press. */
class StatementPagesTest extends TestCase
{
    use MakesStatements;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Setting::put('ai_extraction', 'off');
        $this->actingAs(User::factory()->create());
    }

    public function test_a_pdf_uploaded_on_imports_needs_no_account_and_opens_its_preview_without_importing(): void
    {
        $file = UploadedFile::fake()->createWithContent('monthly-statement-2024-04.pdf', $this->pdfOf($this->aprilText()));
        $response = $this->post('/imports/preview', ['file' => $file]);

        $doc = Document::query()->firstOrFail();
        $response->assertRedirect('/imports/statements/'.$doc->id);
        $this->assertSame(['bank_statement', 'upload', 'read'], [$doc->kind, $doc->source, $doc->statementRead->status]);
        $this->assertSame(0, BankTransaction::query()->count());
        $this->assertSame(0, ImportBatch::query()->count());

        $this->get('/imports/statements/'.$doc->id)->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->component('imports/statement', false)
            ->where('statement.counts.new', 5)->where('statement.check.status', 'passed')->where('statement.last4', '4321')
            ->where('statement.needs', 'account')->where('statement.lines.1.description', 'FASTER PAYMENT FROM ACME EVENTS LTD INV 1042'));
    }

    public function test_a_csv_still_needs_its_account(): void
    {
        $this->post('/imports/preview', ['file' => UploadedFile::fake()->createWithContent('starling.csv', "Date,Description,Amount\n01/04/2024,Coffee,-3.20\n")])
            ->assertSessionHasErrors(['account_id' => 'Choose the account this file is for.']);
        $this->post('/imports/preview', ['file' => UploadedFile::fake()->create('notes.docx', 5)])->assertSessionHasErrors('file');
    }

    public function test_the_press_imports_and_the_statement_leaves_the_waiting_list_and_the_to_do(): void
    {
        $a = $this->bank(['last4' => '4321']);
        $doc = $this->statementDoc($this->aprilText(), kind: 'bank_statement');
        $read = app(StatementReads::class)->prepare($doc, false);
        $item = collect(TodoList::build(50)['items'])->firstWhere('key', 'statements:waiting');
        $this->assertSame('1 bank statement waiting to import', $item['title']);
        $this->assertSame('Apr 2024. Check each one and press Import.', $item['detail']);
        $this->assertSame('/imports#statements', $item['href']);

        $this->get('/imports')->assertInertia(fn (AssertableInertia $p) => $p->where('statements.list.0.document_id', $doc->id)->where('statements.list.0.needs', 'ready'));
        $hash = app(StatementImport::class)->preview($read, $a)['plan_hash'];
        $this->post('/imports/statements/'.$doc->id.'/import', ['account_id' => $a->id, 'plan_hash' => $hash])
            ->assertRedirect('/imports')->assertSessionHas('success', 'Imported 5 lines from monthly-statement-2024-04.pdf into Acme Business.');
        $this->assertSame(5, BankTransaction::query()->count());

        $this->assertNull(collect(TodoList::build(50)['items'])->firstWhere('key', 'statements:waiting'));
        $this->get('/imports')->assertInertia(fn (AssertableInertia $p) => $p->where('statements.list', [])
            ->where('batches.0.document_id', $doc->id));
        $this->get('/documents/'.$doc->id)->assertInertia(fn (AssertableInertia $p) => $p->where('statement.batch.account', 'Acme Business')->where('statement.batch.imported', 5));

        // A second press (another tab) changes nothing.
        $this->post('/imports/statements/'.$doc->id.'/import', ['account_id' => $a->id, 'plan_hash' => $hash])->assertSessionHas('error', StatementImport::ALREADY);
        $this->assertSame(5, BankTransaction::query()->count());

        // Undone: not back on the waiting list.
        $batch = ImportBatch::query()->firstOrFail();
        $this->post('/imports/'.$batch->id.'/revert', ['reason' => 'Wrong account'])->assertRedirect();
        $this->assertSame('reverted', $batch->fresh()->status);
        $this->assertSame(0, BankTransaction::query()->count());
        $this->assertSame([], StatementReads::waiting()->all());
    }

    public function test_the_list_shows_existing_statements_in_order_with_what_each_needs_and_the_gaps(): void
    {
        $this->bank(['last4' => '4321']);
        $may = $this->statementDoc($this->monthText(2024, 5, 126000, [[2, 'TESCO STORES', -1250]]), 'monthly-statement-2024-05.pdf', 'bank_statement');
        $april = $this->statementDoc($this->aprilText(), kind: 'bank_statement');
        $july = $this->statementDoc($this->monthText(2024, 7, 100000, [[2, 'TESCO STORES', -1250]]), 'monthly-statement-2024-07.pdf', 'bank_statement');
        foreach ([$may, $april, $july] as $d) {
            app(StatementReads::class)->prepare($d, false);
        }
        $s = ImportController::statements();

        $this->assertSame([$april->id, $may->id, $july->id], array_column($s['list'], 'document_id'));
        $this->assertSame(['ready', 'ready', 'ready'], array_column($s['list'], 'needs'));
        $this->assertSame(['start' => '2024-04-01', 'end' => '2024-04-30'], $s['list'][0]['period']);
        $this->assertCount(2, $s['gaps']);
        $this->assertSame('The statement to 30 Apr 2024 closes at £1,265.80, but the next opens at £1,260.00 (account ending 4321).', $s['gaps'][0]);
        $this->assertSame('No statement from 1 Jun 2024 to 30 Jun 2024 (account ending 4321).', $s['gaps'][1]);

        $item = collect(TodoList::build(50)['items'])->firstWhere('key', 'statements:waiting');
        $this->assertSame('3 bank statements waiting to import', $item['title']);
        $this->assertSame('Apr 2024 to Jul 2024. Check each one and press Import.', $item['detail']);

        // Snoozed: off the list until the snooze ends.
        Dismissals::dismiss('statements:waiting', 7, null);
        $this->assertNull(collect(TodoList::build(50)['items'])->firstWhere('key', 'statements:waiting'));
    }

    public function test_not_a_bank_statement_takes_it_off_for_good(): void
    {
        $doc = $this->statementDoc($this->aprilText(), kind: 'bank_statement');
        app(StatementReads::class)->prepare($doc, false);
        $this->post('/imports/statements/'.$doc->id.'/not-a-statement')->assertRedirect('/imports');
        $this->assertSame('other', $doc->fresh()->kind);
        $this->assertSame([], StatementReads::waiting()->all());
        $this->artisan('ledger:find-statements')->assertSuccessful();
        $this->assertSame('other', $doc->fresh()->kind);

        // Said to be one after all.
        $this->post('/imports/statements/'.$doc->id.'/read')->assertRedirect();
        $this->assertSame('bank_statement', $doc->fresh()->kind);
        $this->assertNull($doc->fresh()->statementRead->dismissed_at);
    }

    public function test_choosing_the_account_and_adding_a_new_one(): void
    {
        $doc = $this->statementDoc($this->aprilText(), kind: 'bank_statement');
        app(StatementReads::class)->prepare($doc, false);
        $this->post('/imports/statements/'.$doc->id.'/account/new', ['name' => 'Acme Current', 'kind' => 'bank', 'provider' => 'other', 'last4' => '4321'])
            ->assertSessionHas('success', 'Added Acme Current.');
        $this->get('/imports/statements/'.$doc->id)->assertInertia(fn (AssertableInertia $p) => $p->where('statement.needs', 'ready')
            ->where('statement.account.list.0.name', 'Acme Current'));
        $card = $this->bank(['name' => 'Card', 'kind' => 'credit_card']);
        // A bank statement goes only into a bank account: a card account is refused in words, and so is a new card.
        $this->post('/imports/statements/'.$doc->id.'/account', ['account_id' => $card->id])->assertSessionHas('error', StatementAccount::NOT_BANK);
        $this->post('/imports/statements/'.$doc->id.'/account/new', ['name' => 'Acme Card', 'kind' => 'credit_card', 'provider' => 'other'])
            ->assertSessionHas('error', 'This is a bank statement, so the new account must be a bank account.');
        $this->assertSame(0, Account::query()->where('name', 'Acme Card')->count());
        $this->get('/imports/statements/999')->assertRedirect('/imports');
    }

    public function test_a_document_changed_to_bank_statement_by_hand_is_read_and_changed_back_is_dismissed(): void
    {
        $doc = $this->statementDoc($this->aprilText(), 'april.pdf');
        $this->patch('/documents/'.$doc->id, ['kind' => 'bank_statement'])->assertRedirect();
        $this->assertSame('read', $doc->fresh()->statementRead?->status);
        $this->get('/documents/'.$doc->id)->assertInertia(fn (AssertableInertia $p) => $p->where('statement.status', 'read')->where('statement.lines', 5));
        $this->patch('/documents/'.$doc->id, ['kind' => 'other'])->assertRedirect();
        $this->assertNotNull($doc->fresh()->statementRead->dismissed_at);
    }

    public function test_ai_read_all_waits_for_your_press_and_stops_at_the_budget(): void
    {
        Setting::put('ai_extraction', 'manual');
        Setting::put('anthropic_api_key', 'sk-ant-test');
        $ai = new FakeAiClient;
        $this->app->instance(AiClient::class, $ai);
        $text = "Acme Bank statement\nSort code 01-02-03 Account number 87654321\nOpening balance 1,000.00\nClosing balance 987.50\n02 Apr TESCO STORES 12.50 987.50";
        $doc = $this->statementDoc($text, 'statement.pdf', 'bank_statement');
        app(StatementReads::class)->prepare($doc, false);
        $this->assertSame([], $ai->requests);
        $this->get('/imports')->assertInertia(fn (AssertableInertia $p) => $p->where('statements.ai_reads', 1)->where('aiAllowed', true));

        Setting::put('ai_monthly_cap_usd', 0.001);
        $this->post('/imports/statements/read-all')->assertSessionHas('error', StatementAiReader::BUDGET_WORDS);
        $this->assertSame([], $ai->requests);

        Setting::put('ai_monthly_cap_usd', 40);
        $ai->responses[] = FakeAiClient::json(['bank' => 'Acme Bank', 'account_last4' => '4321', 'period_start' => '', 'period_end' => '', 'period_text' => '',
            'opening' => ['pence' => 100000, 'text' => 'Opening balance 1,000.00'], 'closing' => ['pence' => 98750, 'text' => 'Closing balance 987.50'],
            'lines' => [['date' => '2024-04-02', 'date_text' => '02 Apr', 'text' => '02 Apr TESCO STORES 12.50 987.50', 'amount_pence' => -1250, 'balance_pence' => 98750]]]);
        // Read in the worker (the test queue runs it at once), not in the web request.
        Queue::fake();
        $this->post('/imports/statements/read-all')->assertSessionHas('success', 'Reading 1 statement. It shows here when it’s done. Reload the page in a minute or two.');
        Queue::assertPushedOn(QuickEntries::READ_QUEUE, ReadStatement::class, fn (ReadStatement $j) => $j->documentId === $doc->id);
        $this->assertSame([], $ai->requests);
        (new ReadStatement($doc->id))->handle(app(StatementReads::class));
        $this->assertCount(1, $ai->requests);
        $this->assertSame('read', $doc->fresh()->statementRead->status);
    }

    private int $sent = 0;

    private function fakeTelegram(string $pdf): void
    {
        Setting::put('telegram_bot_token', '123:abc');
        Setting::put('telegram_chat_id', '42');
        Http::fake([
            'api.telegram.org/file/*' => Http::response($pdf),
            'api.telegram.org/*' => function (Request $r) {
                if (str_ends_with($r->url(), '/getFile')) {
                    return Http::response(['ok' => true, 'result' => ['file_path' => 'documents/statement.pdf']]);
                }

                return Http::response(['ok' => true, 'result' => ['message_id' => ++$this->sent]]);
            },
        ]);
    }

    private function sendPdf(): void
    {
        Telegram::handle(['message' => ['message_id' => 7, 'chat' => ['id' => 42, 'type' => 'private'],
            'document' => ['file_id' => 'f1', 'file_name' => 'monthly-statement-2024-04.pdf', 'mime_type' => 'application/pdf']]],
            app(DocumentIntake::class), app(Assistant::class));
    }

    /** @return list<string> */
    private function replies(): array
    {
        return collect(Http::recorded())->map(fn ($pair) => $pair[0])->filter(fn (Request $r) => str_ends_with($r->url(), '/sendMessage'))
            ->map(fn (Request $r) => (string) $r['text'])->values()->all();
    }

    public function test_telegram_says_what_the_statement_is_and_imports_nothing(): void
    {
        $this->bank(['last4' => '4321']);
        $this->fakeTelegram($this->pdfOf($this->aprilText()));
        $this->sendPdf();

        $this->assertSame(['This looks like a bank statement for Acme Business (account ending 4321), 1–30 Apr 2024. 5 lines, 0 already in Expend, 5 new. '
            .'It adds up: opening £1,000.00, closing £1,265.80. Nothing is imported until you press Import.'], $this->replies());
        $button = collect(Http::recorded())->map(fn ($p) => $p[0])->first(fn (Request $r) => str_ends_with($r->url(), '/sendMessage'))['reply_markup'];
        $this->assertStringContainsString('Open the statement', (string) json_encode($button));
        $this->assertStringContainsString('/imports/statements/', (string) json_encode($button, JSON_UNESCAPED_SLASHES));
        $this->assertStringNotContainsString('"Import"', (string) json_encode($button), 'no Import button in Telegram');
        $this->assertSame(0, BankTransaction::query()->count());
        $this->assertSame(0, ImportBatch::query()->count());
    }

    public function test_telegram_with_ai_on_reads_the_text_first_and_spends_nothing_when_that_is_enough(): void
    {
        Setting::put('ai_extraction', 'auto');
        Setting::put('anthropic_api_key', 'sk-ant-test');
        $ai = new FakeAiClient;
        $this->app->instance(AiClient::class, $ai);
        $this->fakeTelegram($this->pdfOf($this->aprilText()));
        $this->sendPdf();

        $this->assertSame([], $ai->requests);
        $replies = $this->replies();
        $this->assertSame('Got monthly-statement-2024-04.pdf. Reading it now…', $replies[0]);
        $this->assertStringStartsWith('This looks like a bank statement from Acme Bank (account ending 4321), 1–30 Apr 2024. 5 lines. Which account is it? Pick it in the app', $replies[1]);
        $this->assertSame('bank_statement', Document::query()->value('kind'));
        $this->assertSame(1, StatementRead::query()->count());
    }
}
