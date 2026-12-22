<?php

namespace Tests\Feature\Statements;

use App\Domain\Ai\AiClient;
use App\Domain\Ai\AnswerForm;
use App\Domain\Documents\AiConfig;
use App\Domain\Statements\StatementAiReader;
use App\Domain\Statements\StatementReads;
use App\Models\AuditEvent;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FakeAiClient;
use Tests\Support\MakesStatements;
use Tests\TestCase;

/** The AI read of a statement's text, when the text alone isn't enough: grounded line by line, within the budget. */
class StatementAiReaderTest extends TestCase
{
    use MakesStatements;
    use RefreshDatabase;

    private FakeAiClient $ai;

    /** Dates without a year and no period or month in its name: the text alone can't date its lines. */
    private const TEXT = "Acme Bank statement\nSort code 01-02-03 Account number 87654321\nOpening balance 1,000.00\nClosing balance 1,484.30\n"
        ."02 Apr TESCO STORES 12.50 987.50\n03 Apr ACME EVENTS LTD 500.00 1,487.50\n04 Apr COFFEE CO 3.20 1,484.30";

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->ai = new FakeAiClient;
        $this->app->instance(AiClient::class, $this->ai);
        Setting::put('anthropic_api_key', 'sk-ant-test');
        Setting::put('ai_extraction', 'manual');
    }

    private function answer(array $lines, array $extra = []): void
    {
        $this->ai->responses[] = FakeAiClient::json($extra + [
            'bank' => 'Acme Bank', 'account_last4' => '4321', 'period_start' => '', 'period_end' => '', 'period_text' => '',
            'opening' => ['pence' => 100000, 'text' => 'Opening balance 1,000.00'], 'closing' => ['pence' => 148430, 'text' => 'Closing balance 1,484.30'],
            'lines' => $lines,
        ]);
    }

    private function line(string $date, string $dateText, string $text, int $amount, ?int $balance): array
    {
        return ['date' => $date, 'date_text' => $dateText, 'text' => $text, 'amount_pence' => $amount, 'balance_pence' => $balance];
    }

    private function goodLines(): array
    {
        return [$this->line('2024-04-02', '02 Apr', '02 Apr TESCO STORES 12.50 987.50', -1250, 98750),
            $this->line('2024-04-03', '03 Apr', '03 Apr ACME EVENTS LTD 500.00 1,487.50', 50000, 148750),
            $this->line('2024-04-04', '04 Apr', '04 Apr COFFEE CO 3.20 1,484.30', -320, 148430)];
    }

    public function test_the_ai_reads_the_text_not_the_pdf_with_a_small_answer_form_and_every_line_checked(): void
    {
        $doc = $this->statementDoc(self::TEXT, 'statement.pdf', 'bank_statement');
        $this->assertSame('needs_ai', app(StatementReads::class)->prepare($doc, false)->status);
        $this->assertSame([], $this->ai->requests, 'no AI without the press');

        $this->answer($this->goodLines());
        $read = app(StatementReads::class)->prepare($doc->fresh(), true);

        $this->assertSame(['read', 'ai', 'passed'], [$read->status, $read->method, $read->check_status]);
        $this->assertSame([-1250, 50000, -320], array_column($read->lines, 'amount_pence'));
        $request = $this->ai->requests[0];
        $this->assertSame(AiConfig::STATEMENT_MODEL, $request['model']);
        $this->assertIsString($request['messages'][0]['content'], 'the statement’s text, never the PDF');
        $this->assertStringContainsString('<statement>', $request['messages'][0]['content']);
        $this->assertStringNotContainsString('base64', json_encode($request));
        $this->assertSame('json_schema', $request['outputConfig']['format']['type']);
        $this->assertLessThanOrEqual(4, AnswerForm::unions(StatementAiReader::schema()));
        $this->assertGreaterThan(0, $read->cost_usd);
        $this->assertSame('ai', AuditEvent::query()->where('action', 'statement.read')->latest('id')->value('actor'));
    }

    public function test_a_made_up_line_is_not_grounded_and_the_statement_would_be_held(): void
    {
        $doc = $this->statementDoc(self::TEXT, 'statement.pdf', 'bank_statement');
        $lines = $this->goodLines();
        $lines[] = $this->line('2024-04-04', '04 Apr', '04 Apr EXAMPLE SHOP 99.00', -9900, null);
        $this->answer($lines);
        $read = app(StatementReads::class)->prepare($doc, true);

        $this->assertSame(['partial', 'failed'], [$read->status, $read->check_status]);
        $this->assertFalse($read->lines[3]['grounded']);
        $this->assertSame('Not found in the statement’s text.', $read->lines[3]['note']);
        $this->assertStringContainsString('1 line wasn’t found in the statement’s text', $read->check_notes);
    }

    public function test_a_date_the_printed_date_doesnt_give_is_not_grounded(): void
    {
        $doc = $this->statementDoc(self::TEXT, 'statement.pdf', 'bank_statement');
        $lines = $this->goodLines();
        $lines[1]['date'] = '2024-04-09';
        $this->answer($lines);
        $read = app(StatementReads::class)->prepare($doc, true);

        $this->assertFalse($read->lines[1]['grounded']);
        $this->assertSame('Its date isn’t printed in the statement.', $read->lines[1]['note']);
        $this->assertSame('partial', $read->status);
    }

    public function test_without_budget_nothing_is_sent_and_it_waits_for_your_press(): void
    {
        Setting::put('ai_monthly_cap_usd', 0.001);
        $doc = $this->statementDoc(self::TEXT, 'statement.pdf', 'bank_statement');
        $read = app(StatementReads::class)->prepare($doc, true);

        $this->assertSame([], $this->ai->requests);
        $this->assertSame(['waiting_budget', StatementAiReader::BUDGET_WORDS], [$read->status, $read->error]);
        $this->assertSame('budget', StatementReads::needs($read));
    }

    public function test_with_ai_reading_off_or_no_key_there_is_no_call(): void
    {
        Setting::put('ai_extraction', 'off');
        $doc = $this->statementDoc(self::TEXT, 'statement.pdf', 'bank_statement');
        $read = app(StatementReads::class)->prepare($doc, true);
        $this->assertSame('needs_ai', $read->status);
        $this->assertSame(StatementReads::AI_OFF, app(StatementReads::class)->readWithAi($read)->error);

        Setting::put('ai_extraction', 'manual');
        Setting::put('anthropic_api_key', null);
        config(['services.anthropic.key' => null]);
        app(StatementReads::class)->readWithAi($read->fresh());
        $this->assertSame([], $this->ai->requests);
    }

    public function test_a_long_statement_is_read_a_few_pages_at_a_time_and_its_lines_kept_in_order(): void
    {
        $filler = implode("\n", array_fill(0, 300, 'Important information about your account and our charges for example.'));
        $pages = [];
        foreach ([[2, 'TESCO STORES', '12.50', '987.50'], [3, 'ACME EVENTS LTD', '500.00', '1,487.50'], [4, 'COFFEE CO', '3.20', '1,484.30']] as $i => [$d, $w, $a, $b]) {
            $pages[] = '[page '.($i + 1).']'."\n".($i === 0 ? "Acme Bank statement\nOpening balance 1,000.00\nClosing balance 1,484.30\n" : '')."0{$d} Apr {$w} {$a} {$b}\n".$filler;
        }
        $doc = $this->statementDoc(implode("\n\n", $pages), 'statement.pdf', 'bank_statement');
        $this->assertCount(3, StatementAiReader::parts($doc->text));
        foreach ($this->goodLines() as $line) {
            $this->answer([$line]);
        }
        $read = app(StatementReads::class)->prepare($doc, true);

        $this->assertCount(3, $this->ai->requests);
        $this->assertSame(['2024-04-02', '2024-04-03', '2024-04-04'], array_column($read->lines, 'date'));
        $this->assertSame('read', $read->status);
    }
}
