<?php

namespace Tests\Feature\Telegram;

use App\Domain\Ai\Assistant;
use App\Domain\Documents\DocumentIntake;
use App\Domain\Intel\Cycle\CycleContext;
use App\Domain\Intel\Cycle\Steps\RecommendAlerts;
use App\Domain\Invoices\InvoiceService;
use App\Domain\Telegram\Links;
use App\Domain\Telegram\Telegram;
use App\Models\Account;
use App\Models\BankTransaction;
use App\Models\Document;
use App\Models\Finding;
use App\Models\ImportBatch;
use App\Models\Invoice;
use App\Models\Opportunity;
use App\Models\Setting;
use App\Models\User;
use App\Models\WorkJob;
use App\Support\UkTaxYear;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Telegram replies without bare links: an address to this site in a message's words becomes a button with words
 * (Links::split, applied in Telegram::api to every text sent), on its own row after the message's own buttons, never
 * twice; a toast only loses it. Every other test's Telegram texts are checked too (TestCase::bareTelegramLinks).
 */
class LinksTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<array{method:string, data:array}> */
    private array $calls = [];

    /** Telegram refuses a message with a link button (as it does a URL it won't take). */
    private bool $refuseLinkButtons = false;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Setting::put('telegram_bot_token', '123:abc');
        Setting::put('telegram_chat_id', '42');
        Setting::put('telegram_webhook_secret', 'secret');
        Setting::put('telegram_buttons_on', true);
        Setting::put('job_finder_auto', false);
        Setting::put('business_name', 'Alex Smith Sound');
        Setting::put('business_address', "1 High Street\nLeeds LS1 1AA");
        Http::fake(['api.telegram.org/*' => function (Request $r) {
            $this->calls[] = ['method' => basename((string) parse_url($r->url(), PHP_URL_PATH)), 'data' => $r->data()];
            $links = collect($r->data()['reply_markup']['inline_keyboard'] ?? [])->flatten(1)->contains(fn ($b) => isset($b['url']));

            return $this->refuseLinkButtons && $links
                ? Http::response(['ok' => false, 'description' => 'Bad Request: inline keyboard button URL is invalid'], 400)
                : Http::response(['ok' => true, 'result' => ['message_id' => count($this->calls)]]);
        }]);
    }

    /** @return list<array> what was sent with one method */
    private function sent(string $method): array
    {
        return array_values(array_map(fn ($c) => $c['data'], array_filter($this->calls, fn ($c) => $c['method'] === $method)));
    }

    /** @return array<string, string> a message's link buttons: words => address */
    private static function linkButtons(array $data): array
    {
        $buttons = array_merge([], ...array_values($data['reply_markup']['inline_keyboard'] ?? []));

        return array_column(array_filter($buttons, fn ($b) => isset($b['url'])), 'url', 'text');
    }

    private function payment(int $pence, string $description): BankTransaction
    {
        $account = Account::query()->firstOrCreate(['name' => 'Starling Business'], ['kind' => 'bank', 'provider' => 'starling']);
        $batch = ImportBatch::query()->firstOrCreate(['account_id' => $account->id, 'original_filename' => 't.csv'], ['file_sha256' => str_repeat('a', 64), 'stored_path' => 'x']);

        return BankTransaction::query()->create([
            'account_id' => $account->id, 'import_batch_id' => $batch->id, 'posted_on' => '2026-11-20', 'tax_year' => UkTaxYear::fromDate(new \DateTimeImmutable('2026-11-20'))->label(),
            'description' => $description, 'counterparty' => $description, 'merchant_key' => strtoupper(strtok($description, ' ')), 'amount_pence' => $pence, 'raw' => [],
            'fingerprint' => hash('sha256', $pence.$description), 'occurrence' => 1,
        ]);
    }

    private function press(string $data, string $queryId = 'q1', string $text = 'To do'): void
    {
        $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'secret')->postJson('/hooks/telegram', ['callback_query' => [
            'id' => $queryId, 'data' => $data,
            'message' => ['message_id' => 7, 'date' => now()->getTimestamp(), 'chat' => ['id' => '42'], 'text' => $text],
        ]])->assertOk();
    }

    public function test_split_takes_links_to_this_site_out_of_the_words_as_the_web_does(): void
    {
        $u = rtrim(url('/'), '/');
        $cases = [
            // ": " before a link goes with it; the sentence it ended gets a full stop.
            ["Check it and press Issue: {$u}/invoices/12", 'Check it and press Issue.', ['Open the invoice' => "{$u}/invoices/12"]],
            // A space before it goes; the full stop after it stays.
            ["It’s on the to-do list {$u}/todo.", 'It’s on the to-do list.', ['Open the to-do list' => "{$u}/todo"]],
            ["That doesn’t fit Acme Events any more: open it in the Inbox. {$u}/inbox", 'That doesn’t fit Acme Events any more: open it in the Inbox.', ['Open the Inbox' => "{$u}/inbox"]],
            // Mid-sentence: the comma after it stays, no full stop is added.
            ["Kept it: {$u}/documents/4, then read it.", 'Kept it, then read it.', ['Open the document' => "{$u}/documents/4"]],
            // Two links, the same words, listed with "and": the "and" goes with them; numbered in the order they came; the
            // same address twice is one button.
            ["Jobs: {$u}/jobs/5 and {$u}/jobs/9. Again {$u}/jobs/5", 'Jobs. Again.', ['Open the job (1)' => "{$u}/jobs/5", 'Open the job (2)' => "{$u}/jobs/9"]],
            ["Your jobs this week: {$u}/jobs/1, {$u}/jobs/1#days.", 'Your jobs this week.', ['Open the job' => "{$u}/jobs/1", 'Add days' => "{$u}/jobs/1#days"]],
            // A list, one item a line: each button is named by its item.
            ["This week:\n• Arena load-in, Mon: {$u}/jobs/5\n• Leeds Festival, Wed: {$u}/jobs/9\n- **Gala dinner at the Grand Hotel ballroom** (Fri): {$u}/jobs/12",
                "This week:\n• Arena load-in, Mon.\n• Leeds Festival, Wed.\n- **Gala dinner at the Grand Hotel ballroom** (Fri)",
                ['Open Arena load-in' => "{$u}/jobs/5", 'Open Leeds Festival' => "{$u}/jobs/9", 'Open Gala dinner at the Grand…' => "{$u}/jobs/12"]],
            // Brackets, quotes, angle brackets and bold marks round a link go with it; ! ? and a full stop after it stay.
            ["Your next job is Arena load-in ({$u}/jobs/5). The one after is Leeds ({$u}/jobs/9), on Friday.",
                'Your next job is Arena load-in. The one after is Leeds, on Friday.', ['Open the job (1)' => "{$u}/jobs/5", 'Open the job (2)' => "{$u}/jobs/9"]],
            ["I added Acme Awards (20 Mar) ({$u}/jobs/1).", 'I added Acme Awards (20 Mar).', ['Open the job' => "{$u}/jobs/1"]],
            ["Its page: \"{$u}/jobs/5\"", 'Its page.', ['Open the job' => "{$u}/jobs/5"]],
            ["Its page: <{$u}/jobs/5>", 'Its page.', ['Open the job' => "{$u}/jobs/5"]],
            ["Its page: **{$u}/jobs/5**", 'Its page.', ['Open the job' => "{$u}/jobs/5"]],
            // "…is" before a link that ends its sentence says where it is, after a closing quote too.
            ["The job is “{$u}/jobs/1”.", 'The job is below.', ['Open the job' => "{$u}/jobs/1"]],
            ["Acme Awards is booked: {$u}/jobs/1!", 'Acme Awards is booked!', ['Open the job' => "{$u}/jobs/1"]],
            // A comma that brought the link in goes when the sentence ends with it.
            ["Is this the one you mean, {$u}/jobs/1?", 'Is this the one you mean?', ['Open the job' => "{$u}/jobs/1"]],
            ["Is this the one you mean, “{$u}/jobs/1”?", 'Is this the one you mean?', ['Open the job' => "{$u}/jobs/1"]],
            // So does an "and" that brought it in.
            ["Pick a day and {$u}/jobs/1#days", 'Pick a day.', ['Add days' => "{$u}/jobs/1#days"]],
            // "Here" is the button, under the words.
            ["You can open it here: {$u}/jobs/1", 'You can open it below.', ['Open the job' => "{$u}/jobs/1"]],
            // A bracket that nothing closes stays.
            ["See ({$u}/jobs/5 and more)", 'See (and more)', ['Open the job' => "{$u}/jobs/5"]],
            // No link: exactly as it was, no full stop added.
            ['Nothing needs you this week. 👍', 'Nothing needs you this week. 👍', []],
            // A link to another site stays in the words.
            ["Read https://www.gov.uk/simpler-income-tax and {$u}/todo", 'Read https://www.gov.uk/simpler-income-tax.', ['Open the to-do list' => "{$u}/todo"]],
            // Your Gmail becomes a button.
            ['It’s in your drafts: https://mail.google.com/mail/u/0/#drafts', 'It’s in your drafts.', ['Open in Gmail' => 'https://mail.google.com/mail/u/0/#drafts']],
            // Lines are kept, and a link on a line of its own takes its line (no full stop for it).
            ["Read it.\nPossible work: Acme Awards. It isn’t a job until you say so: {$u}/opportunities/3\nPO 4471: 2 lines.\n{$u}/documents/9",
                "Read it.\nPossible work: Acme Awards. It isn’t a job until you say so.\nPO 4471: 2 lines.",
                ['Open the enquiry or offer' => "{$u}/opportunities/3", 'Open the document' => "{$u}/documents/9"]],
            ["⚠ Payment to HMRC not recorded as tax (£1,200.00)\n{$u}/transactions?year=2026-27&q=HMRC", '⚠ Payment to HMRC not recorded as tax (£1,200.00)', ['Open Transactions' => "{$u}/transactions?year=2026-27&q=HMRC"]],
            // A site whose name only starts like this one's is another site.
            ["See {$u}.example/jobs/5", "See {$u}.example/jobs/5", []],
        ];
        foreach ($cases as [$text, $words, $links]) {
            $split = Links::split($text);
            $this->assertSame($words, $split['text'], $text);
            $this->assertSame($links, array_column($split['links'], 'url', 'text'), $text);
        }
        $this->assertSame('Open the expense', Links::words(url('/go?to=/quick/entries/5')));
        $this->assertSame('Give the fee', Links::words(url('/jobs/5#cancel')));
        $this->assertSame('Open in Expend', Links::words(url('/somewhere-new')));
    }

    /** The web's OPEN_WORDS (resources/js/lib/todo.ts) and Links::WORDS: the same patterns, words and order. */
    public function test_the_words_for_a_link_are_the_same_on_the_web_and_in_telegram(): void
    {
        $js = (string) file_get_contents(resource_path('js/lib/todo.ts'));
        $block = substr($js, strpos($js, 'const OPEN_WORDS'), strpos($js, '];', strpos($js, 'const OPEN_WORDS')) - strpos($js, 'const OPEN_WORDS'));
        preg_match_all("~^\s*\[/(.+)/, '([^']+)'\],\s*$~m", $block, $m, PREG_SET_ORDER);
        $web = array_column($m, 2, 1);

        $this->assertNotEmpty($web);
        $this->assertSame(Links::WORDS, $web);
        $this->assertStringContainsString("if (href.startsWith('".Telegram::GMAIL."')) return '".Links::GMAIL."';", $js);
    }

    public function test_the_weekly_digest_points_to_the_to_do_list_with_a_button(): void
    {
        WorkJob::query()->create(['title' => 'Arena load-out', 'starts_on' => now()->subDays(3)->format('Y-m-d'), 'ends_on' => now()->subDays(2)->format('Y-m-d'), 'status' => 'booked', 'fee_pence' => 45000]);

        $this->assertGreaterThan(0, Telegram::sendTodo('42'));
        $summary = $this->sent('sendMessage')[0];
        $this->assertStringEndsWith("\n\nThe most urgent below; everything is on the to-do list.", $summary['text']);
        $this->assertSame(['Open the to-do list' => url('/todo')], self::linkButtons($summary));
    }

    public function test_a_refusal_pressed_in_telegram_keeps_its_link_as_a_button_and_its_toast_has_none(): void
    {
        $tx = $this->payment(45000, 'Acme Events');

        $this->press(Telegram::callbackData('tx_personal', (string) $tx->id));

        $toast = $this->sent('answerCallbackQuery')[0]['text'];
        $this->assertSame('⚠ Money in isn’t marked personal from here: open Acme Events in the Inbox to say what it was.', $toast);
        $edit = $this->sent('editMessageText')[0];
        $this->assertSame("To do\n\n⚠ Money in isn’t marked personal from here: open Acme Events in the Inbox to say what it was.", $edit['text']);
        $this->assertSame([[['text' => 'Open the Inbox', 'url' => url('/inbox')]]], $edit['reply_markup']['inline_keyboard'], 'The press buttons go; the link stays');
    }

    public function test_a_press_that_did_something_gets_its_link_once(): void
    {
        $job = WorkJob::query()->create(['title' => 'Gala', 'starts_on' => '2026-11-14', 'ends_on' => '2026-11-14', 'status' => 'done', 'po_number' => 'PO-1']);
        $draft = Invoice::query()->create(['work_job_id' => $job->id, 'status' => 'draft', 'total_minor' => 0, 'bill_to_name' => 'Acme Events']);

        $this->press(Telegram::callbackData('job_invoice', (string) $job->id));

        $this->assertSame('✓ Gala already has a draft invoice, so no new one was made. Check it and press Issue.', $this->sent('answerCallbackQuery')[0]['text']);
        $edit = $this->sent('editMessageText')[0];
        $this->assertStringEndsWith('Check it and press Issue.', $edit['text']);
        // followUp's "Check the invoice" goes to the same address: no second button for it.
        $this->assertSame(['Check the invoice' => url('/invoices/'.$draft->id)], self::linkButtons($edit));

        // They've paid: the words' link and followUp's "Link a payment" are the same, Undo stays a press.
        $invoice = app(InvoiceService::class)->issue(tap($draft->fresh(), fn ($d) => app(InvoiceService::class)->updateDraft($d, [], [['description' => 'Show day', 'quantity' => '1', 'unit_price' => '450.00']]))->fresh(), '2026-11-15')->fresh();
        $this->press(Telegram::callbackData('inv_paid_wait', (string) $invoice->id), 'q2');
        $edit = $this->sent('editMessageText')[1];
        $this->assertStringEndsWith('Link the payment when it’s in.', $edit['text']);
        $rows = $edit['reply_markup']['inline_keyboard'];
        $this->assertSame('Undo', $rows[0][0]['text']);
        $this->assertSame(['Link a payment' => url('/invoices/'.$invoice->id.'#payments')], self::linkButtons($edit));
        $this->assertSame([[['text' => 'Link a payment', 'url' => url('/invoices/'.$invoice->id.'#payments')]]], array_slice($rows, -1), 'The link on its own row, after the presses');
    }

    public function test_the_changed_since_answer_points_to_the_to_do_list(): void
    {
        $tx = $this->payment(-1250, 'Stage hire');

        // A button whose fingerprint no longer matches what it was offered on.
        $this->press('t|tx_personal|'.$tx->id.'|abcdef');
        $this->assertSame('⚠ This has changed since this message, so nothing was done: check it on the to-do list.', $this->sent('answerCallbackQuery')[0]['text']);
        $this->assertSame(['Open the to-do list' => url('/todo')], self::linkButtons($this->sent('editMessageText')[0]));

        // An old button with no fingerprint: only a toast, its words still say where to look.
        $this->press('t|tx_personal|'.$tx->id, 'q2');
        $this->assertSame('This has changed since this message, so nothing was done: check it on the to-do list.', $this->sent('answerCallbackQuery')[1]['text']);
        $this->assertCount(1, $this->sent('editMessageText'));
    }

    public function test_a_toast_loses_its_link_before_it_is_cut_to_length(): void
    {
        $words = str_repeat('Some words about it. ', 8).'Open it in the Inbox: '.url('/inbox').' and then decide what it was, so it isn’t asked again.';

        Telegram::api('answerCallbackQuery', ['callback_query_id' => 'q9', 'text' => $words]);

        $toast = $this->sent('answerCallbackQuery')[0];
        $this->assertSame(mb_substr(Links::split($words)['text'], 0, Telegram::TEXT_LIMITS['answerCallbackQuery']), $toast['text']);
        $this->assertStringNotContainsString('http', $toast['text']);
        $this->assertArrayNotHasKey('reply_markup', $toast);
    }

    public function test_forwarded_messages_and_read_documents_reply_with_buttons(): void
    {
        Setting::put('ai_extraction', 'off');
        $forward = fn (string $text, int $id) => Telegram::handle(['message' => ['message_id' => $id, 'chat' => ['id' => 42, 'type' => 'private'], 'text' => $text, 'date' => now()->timestamp,
            'forward_origin' => ['type' => 'user', 'sender_user' => ['id' => 999, 'first_name' => 'Alex', 'last_name' => 'Smith'], 'date' => now()->subHour()->timestamp]]],
            app(DocumentIntake::class), app(Assistant::class));

        $forward('Hi Sam, are you free on 20 March for the Acme Awards at ExCeL London? £300 a day. Alex', 5);
        $o = Opportunity::query()->sole();
        $work = $this->sent('sendMessage')[0];
        $this->assertStringStartsWith('Kept the message from Alex Smith. It looks like work: ', $work['text']);
        $this->assertStringEndsWith('Check it, and make it a job if you take it.', $work['text']);
        $this->assertSame(['Open the enquiry or offer' => url('/opportunities/'.$o->id)], self::linkButtons($work));

        $forward('Thanks for last night, great show.', 6);
        $doc = Document::query()->where('source', 'telegram')->latest('id')->first();
        $none = $this->sent('sendMessage')[1];
        $this->assertSame('Kept the message from Alex Smith. Nothing in it looks like work offered.', $none['text']);
        $this->assertSame(['Open the document' => url('/documents/'.$doc->id)], self::linkButtons($none));

        // A document read: its summary, the work it offers and the document itself, each a button.
        $read = Document::query()->where('source', 'telegram')->orderBy('id')->firstOrFail();
        $read->update(['status' => 'read', 'summary' => 'An offer from Alex Smith.']);
        Opportunity::query()->whereKey($o->id)->update(['fingerprint' => sha1('document:'.$read->id)]);
        Telegram::readReply($read->fresh(), '42');
        $summary = $this->sent('sendMessage')[2];
        $this->assertSame("An offer from Alex Smith.\nPossible work: {$o->title} (".mb_strtolower(Opportunity::STATUSES[$o->status]).'). It isn’t a job until you say so.', $summary['text']);
        $this->assertSame(['Open the enquiry or offer' => url('/opportunities/'.$o->id), 'Open the document' => url('/documents/'.$read->id)], self::linkButtons($summary));
    }

    public function test_the_audit_alarm_points_to_the_to_do_list_with_a_button(): void
    {
        $this->assertTrue(Telegram::auditAlarm(['checked' => 41, 'broken_at' => 42]));

        $alarm = $this->sent('sendMessage')[0];
        $this->assertStringEndsWith('Compare the records with a backup before you lock or file a year.', $alarm['text']);
        $this->assertSame(['Open the to-do list' => url('/todo')], self::linkButtons($alarm));
    }

    public function test_a_long_reply_has_its_buttons_on_the_last_part(): void
    {
        $long = str_repeat('A line about your jobs and money. ', 150).'See it on its page: '.url('/jobs/5');

        Telegram::reply('42', $long);

        $parts = $this->sent('sendMessage');
        $this->assertCount(2, $parts);
        $this->assertArrayNotHasKey('reply_markup', $parts[0]);
        $this->assertSame(Telegram::TEXT_LIMITS['sendMessage'], mb_strlen($parts[0]['text']));
        $this->assertStringEndsWith('See it on its page.', $parts[1]['text']);
        $this->assertSame(['Open the job' => url('/jobs/5')], self::linkButtons($parts[1]));
    }

    /** Telegram refuses the link buttons: the message is sent again as written, so its link still gets you there. */
    public function test_a_message_whose_link_button_is_refused_is_sent_again_with_the_link_in_its_words(): void
    {
        $this->refuseLinkButtons = true;

        Telegram::reply('42', 'Gmail needs reconnecting. Open Settings › Integrations › Gmail and press Connect Gmail. '.url('/settings/integrations#gmail'));

        $sent = $this->sent('sendMessage');
        $this->assertCount(2, $sent);
        $this->assertSame('Gmail needs reconnecting. Open Settings › Integrations › Gmail and press Connect Gmail.', $sent[0]['text']);
        $this->assertSame(['Open Gmail settings' => url('/settings/integrations#gmail')], self::linkButtons($sent[0]));
        $this->assertSame("Gmail needs reconnecting. Open Settings › Integrations › Gmail and press Connect Gmail.\n".url('/settings/integrations#gmail'), $sent[1]['text']);
        $this->assertArrayNotHasKey('reply_markup', $sent[1]);
    }

    /** An address the assistant gave that nothing it looked at has is never one tap away: shown as its path, and flagged. */
    public function test_an_unverified_link_in_an_answer_is_shown_as_its_path(): void
    {
        $answer = 'It’s job 99: '.url('/jobs/99').'. The rules: https://www.gov.uk/x';
        $unmatched = ['link '.url('/jobs/99'), 'link https://www.gov.uk/x'];

        Telegram::reply('42', Telegram::unverifiedAsPaths($answer, $unmatched).Telegram::answerWarnings($unmatched, []));

        $reply = $this->sent('sendMessage')[0];
        $this->assertSame("It’s job 99: /jobs/99. The rules: https://www.gov.uk/x\n\n⚠ Not found in your records: link /jobs/99, link https://www.gov.uk/x. Treat these as unverified.", $reply['text']);
        $this->assertArrayNotHasKey('reply_markup', $reply);
    }

    /**
     * Every text Expend sends to Telegram goes through Telegram::api(), which takes its links out: no code reaches the
     * bot API another way, and the only one that sends words as written is the plain-text message sent again after
     * Telegram refused buttons.
     */
    public function test_nothing_reaches_telegram_without_its_links_taken_out(): void
    {
        $outside = [];
        $plain = [];
        foreach (Finder::create()->files()->in(app_path())->name('*.php') as $file) {
            $code = (string) file_get_contents($file->getRealPath());
            $name = str_replace(app_path().'/', '', $file->getRealPath());
            if (str_contains($code, 'api.telegram.org') && $name !== 'Domain/Telegram/Telegram.php') {
                $outside[] = $name;
            }
            if (str_contains($code, 'sendPlain(') && $name !== 'Domain/Telegram/Telegram.php') {
                $plain[] = $name;
            }
        }
        $this->assertSame([], $outside, 'Only Telegram.php talks to the bot API');
        $this->assertSame(['Console/Commands/JobFinishedNudges.php'], $plain, 'Words sent as written only for the plain-text message after refused buttons');

        // In Telegram.php, the bot API itself (post()) is called only by api() and sendPlain(); the file download is a GET.
        $telegram = (string) file_get_contents(app_path('Domain/Telegram/Telegram.php'));
        preg_match_all('/public static function (\w+)|private static function (\w+)|self::post\(/', $telegram, $m, PREG_SET_ORDER);
        $callers = [];
        $in = null;
        foreach ($m as $hit) {
            if (($hit[1] ?? '') !== '' || ($hit[2] ?? '') !== '') {
                $in = $hit[1] !== '' ? $hit[1] : $hit[2];
            } else {
                $callers[] = $in;
            }
        }
        $this->assertSame(['api', 'api', 'api', 'sendPlain'], $callers);
        $this->assertSame(1, substr_count($telegram, 'api.telegram.org/bot{$token}'));
        $this->assertSame(1, substr_count($telegram, "Http::timeout(60)->get('https://api.telegram.org/file/bot"));
    }

    /** The check every test gets after it (TestCase::bareTelegramLinks) finds a bare link that got past api(). */
    public function test_the_check_after_every_test_finds_a_bare_link(): void
    {
        Http::post('https://api.telegram.org/bot123:abc/sendMessage', ['chat_id' => '42', 'text' => 'Open it: '.url('/inbox')]);
        $this->assertSame(['sendMessage: Open it: '.url('/inbox')], $this->bareTelegramLinks());

        // Sent again as plain words right after Telegram refused a message: allowed, it's the only way there.
        Http::fake([]); // the record starts again; the fake Telegram stays
        $this->refuseLinkButtons = true;
        Http::post('https://api.telegram.org/bot123:abc/sendMessage', ['chat_id' => '42', 'text' => 'Open it.', 'reply_markup' => ['inline_keyboard' => [[['text' => 'Open the Inbox', 'url' => url('/inbox')]]]]]);
        Http::post('https://api.telegram.org/bot123:abc/sendMessage', ['chat_id' => '42', 'text' => "Open it.\n".url('/inbox')]);
        $this->assertSame([], $this->bareTelegramLinks());

        // Only that one: not the next, nor one after a refused message that had no buttons (Telegram down), nor a caption.
        Http::fake([]);
        Http::post('https://api.telegram.org/bot123:abc/sendMessage', ['chat_id' => '42', 'text' => 'Open it.', 'reply_markup' => ['inline_keyboard' => [[['text' => 'Open the Inbox', 'url' => url('/inbox')]]]]]);
        Http::post('https://api.telegram.org/bot123:abc/sendMessage', ['chat_id' => '42', 'text' => "Open it.\n".url('/inbox')]);
        Http::post('https://api.telegram.org/bot123:abc/sendMessage', ['chat_id' => '42', 'text' => 'Then: '.url('/todo')]);
        Http::post('https://api.telegram.org/bot123:abc/sendPhoto', ['chat_id' => '42', 'caption' => 'Its page: '.url('/documents/4')]);
        $this->assertSame(['sendMessage: Then: '.url('/todo'), 'sendPhoto: Its page: '.url('/documents/4')], $this->bareTelegramLinks());
        Http::fake([]); // the record starts again, for the check after this test
    }

    /**
     * The web (withoutLinks() in resources/js/lib/todo.ts, run in node) reads a message as Telegram (Links::split) does:
     * the same words and addresses for the server's messages and the assistant's ways of writing a link.
     */
    public function test_the_web_reads_a_message_as_telegram_does(): void
    {
        $u = rtrim(url('/'), '/');
        $messages = [
            "Do they owe you anything for Acme Awards? For a cancellation fee, give it on the job’s page: {$u}/jobs/5#cancel",
            "OK: Expend won’t ask about INV-0042 for a week. Link the payment when it’s in: {$u}/invoices/42#payments",
            "That doesn’t fit Acme Events any more: open it in the Inbox. {$u}/inbox",
            "A draft for Acme Events is ready with it: check it and press Issue: {$u}/invoices/43",
            "That job has been cancelled or deleted since, so nothing was added to it. Decide on the possible job in Connections: {$u}/connections?year=2026-27",
            "It isn’t offered or booked yet, so it wasn’t added: open it to add it as a job. {$u}/opportunities/3",
            "This has changed since this message, so nothing was done: check it on the to-do list. {$u}/todo",
            "Kept it: {$u}/documents/4, then read it.",
            "Your next job is Arena load-in ({$u}/jobs/5). The one after is Leeds ({$u}/jobs/9), on Friday.",
            "Its page: \"{$u}/jobs/5\"", "Its page: <{$u}/jobs/5>", "Its page: **{$u}/jobs/5**", "The job is “{$u}/jobs/1”.",
            "Acme Awards is booked: {$u}/jobs/1!", "Is this the one you mean, {$u}/jobs/1?", "Your jobs this week: {$u}/jobs/1, {$u}/jobs/1#days.",
            "Jobs: {$u}/jobs/5 and {$u}/jobs/9.", "You can open it here: {$u}/jobs/1", "See ({$u}/jobs/5 and more)",
            "Is this the one you mean, “{$u}/jobs/1”?", "Pick a day and {$u}/jobs/1#days",
        ];
        $paths = ['/invoices/42#payments', '/invoices/42', '/invoices', '/jobs/finder', '/jobs/calendar?m=2026-03&entry=7', '/jobs/5#cancel', '/jobs/5#days', '/jobs/5',
            '/opportunities/3', '/opportunities', '/documents/40', '/clients/2', '/go?to=/quick/entries/12', '/inbox', '/transactions?q=Acme+Events', '/mileage?year=2026-27',
            '/travel?year=2026-27', '/todo/history', '/todo', '/intel/runs', '/intel', '/years/2025-26', '/connections?year=2026-27', '/settings/integrations#gmail'];
        $urls = [...array_map(fn ($p) => $u.$p, $paths), 'https://mail.google.com/mail/u/0/#drafts'];

        $web = $this->node('globalThis.window = { location: new URL('.json_encode($u.'/todo').') };'
            .'out({ split: '.json_encode($messages, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES).'.map(todo.withoutLinks), words: '.json_encode($urls, JSON_UNESCAPED_SLASHES).'.map(todo.openWords) });');

        foreach ($messages as $i => $message) {
            $split = Links::split($message);
            $this->assertSame(['text' => $split['text'], 'hrefs' => array_column($split['links'], 'url')], $web['split'][$i], $message);
        }
        $this->assertSame(array_map(fn ($url) => Links::words($url), $urls), $web['words']);
    }

    /** An alert from the nightly cycle, as Telegram has it: its words, with its Open the invoice, Snooze a week and Not relevant… */
    private function alert(): array
    {
        Setting::put('intel_cycle', 'on');
        Finding::unguarded(fn () => Finding::query()->create(['key' => 'invoice_unsent:1', 'group' => 'invoice', 'code' => 'invoice.unsent', 'title' => 'Send invoice INV-0001',
            'amount_pence' => 65000, 'currency' => 'GBP', 'direction' => 'owed_to_you', 'href' => '/invoices/1', 'severity' => 'critical', 'first_seen_at' => now(),
            'last_seen_at' => now(), 'state' => 'open', 'reopened' => 0]));
        Setting::put(RecommendAlerts::SENT, ['since' => now()->subDays(3)->toIso8601String()]);
        (new RecommendAlerts)->run(new CycleContext(runId: 1, deadline: now()->addMinute()));
        $alert = $this->sent('sendMessage')[0];
        $this->assertSame('⚠ Send invoice INV-0001 (£650.00)', $alert['text']);
        $this->assertSame(['Open the invoice' => url('/invoices/1')], self::linkButtons($alert));

        return $alert;
    }

    /** Pressed as Telegram sends a press: with the message's words and keyboard as they are now. */
    private function pressOn(array $message, string $label, string $queryId): void
    {
        $data = collect($message['reply_markup']['inline_keyboard'])->flatten(1)->firstWhere('text', $label)['callback_data'] ?? $this->fail('No button '.$label);
        $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'secret')->postJson('/hooks/telegram', ['callback_query' => [
            'id' => $queryId, 'data' => $data,
            'message' => ['message_id' => 7, 'date' => now()->getTimestamp(), 'chat' => ['id' => '42'], 'text' => $message['text'], 'reply_markup' => $message['reply_markup']],
        ]])->assertOk();
    }

    /** A press never takes away the way to the page an alert is about: Snooze a week keeps its Open the invoice. */
    public function test_snoozing_an_alert_keeps_its_link(): void
    {
        $alert = $this->alert();

        $this->pressOn($alert, 'Snooze a week', 'q1');

        $this->assertStringStartsWith('✓ Snoozed for a week', $this->sent('answerCallbackQuery')[0]['text']);
        $edit = $this->sent('editMessageText')[0];
        $this->assertStringStartsWith("⚠ Send invoice INV-0001 (£650.00)\n\n✓ Snoozed for a week", $edit['text']);
        $this->assertSame(['Open the invoice' => url('/invoices/1')], self::linkButtons($edit));
        $this->assertSame([[['text' => 'Open the invoice', 'url' => url('/invoices/1')]]], array_slice($edit['reply_markup']['inline_keyboard'], -1), 'Last, on its own row');
    }

    /** Not relevant… puts the reasons in place of the buttons, the link still under them; the reason pressed keeps it too. */
    public function test_not_relevant_on_an_alert_keeps_its_link(): void
    {
        $alert = $this->alert();

        $this->pressOn($alert, 'Not relevant…', 'q1');

        $reasons = $this->sent('editMessageReplyMarkup')[0];
        $rows = $reasons['reply_markup']['inline_keyboard'];
        $this->assertGreaterThan(1, count($rows));
        $this->assertSame([[['text' => 'Open the invoice', 'url' => url('/invoices/1')]]], array_slice($rows, -1));
        $this->assertTrue(collect($rows)->flatten(1)->contains(fn ($b) => isset($b['callback_data'])), 'The reasons are there');

        $reason = collect($rows)->flatten(1)->first(fn ($b) => isset($b['callback_data']))['text'];
        $this->pressOn(['text' => $alert['text'], 'reply_markup' => $reasons['reply_markup']], $reason, 'q2');

        $this->assertSame('dismissed', Finding::query()->sole()->state);
        $this->assertSame(['Open the invoice' => url('/invoices/1')], self::linkButtons($this->sent('editMessageText')[0]));
    }

    /**
     * An assistant answer's link in brackets, quotes or with ! or ? after it: the button goes to the page itself, and
     * the words read well, through reply() as an answer is sent (its links are taken out once, and passed on).
     */
    public function test_an_answers_links_go_to_their_pages_and_its_words_read_well(): void
    {
        $job = WorkJob::query()->create(['title' => 'Acme Awards', 'starts_on' => '2026-03-20', 'ends_on' => '2026-03-20', 'status' => 'booked']);
        $link = url('/jobs/'.$job->id);
        $cases = [
            "I added Acme Awards (20 Mar) ({$link})." => 'I added Acme Awards (20 Mar).',
            "Acme Awards is booked: {$link}!" => 'Acme Awards is booked!',
            "Is this the one you mean, {$link}?" => 'Is this the one you mean?',
            "Its page: \"{$link}\"" => 'Its page.',
            "Its page: <{$link}>" => 'Its page.',
            "The job is “{$link}”." => 'The job is below.',
        ];
        $this->actingAs(User::factory()->create());
        foreach ($cases as $answer => $words) {
            $this->calls = [];
            Telegram::reply('42', $answer);
            $sent = $this->sent('sendMessage')[0];
            $this->assertSame($words, $sent['text'], $answer);
            $this->assertSame(['Open the job' => $link], self::linkButtons($sent), $answer);
            // Pressing it: the job's page.
            $this->get(substr($link, strlen(rtrim(url('/'), '/'))))->assertOk();
        }

        // Several jobs, one a line: each button says which.
        $this->calls = [];
        Telegram::reply('42', "This week:\n• Arena load-in, Mon: ".url('/jobs/5')."\n• Leeds Festival, Wed: ".url('/jobs/9'));
        $sent = $this->sent('sendMessage')[0];
        $this->assertSame("This week:\n• Arena load-in, Mon.\n• Leeds Festival, Wed.", $sent['text']);
        $this->assertSame(['Open Arena load-in' => url('/jobs/5'), 'Open Leeds Festival' => url('/jobs/9')], self::linkButtons($sent));
    }

    /** A link the assistant may have made up is never a button, whatever is round it: written as its path, and flagged. */
    public function test_an_unverified_link_in_quotes_or_brackets_is_never_a_button(): void
    {
        foreach (['Its page is "'.url('/jobs/99').'".', 'Its page is <'.url('/jobs/99').'>.', 'Its page is “'.url('/jobs/99').'”.', 'Its page is ['.url('/jobs/99').'].', "Its page is '".url('/jobs/99')."'."] as $answer) {
            $this->calls = [];
            $unmatched = Assistant::unmatchedLinks($answer, []);
            $this->assertCount(1, $unmatched, $answer);

            Telegram::reply('42', Telegram::unverifiedAsPaths($answer, $unmatched).Telegram::answerWarnings($unmatched, []));

            $reply = $this->sent('sendMessage')[0];
            $this->assertArrayNotHasKey('reply_markup', $reply, $answer);
            $this->assertStringContainsString('/jobs/99', $reply['text']);
            $this->assertStringEndsWith('⚠ Not found in your records: link /jobs/99. Treat these as unverified.', $reply['text'], $answer);
        }
        // A real one beside it is still a button.
        $this->calls = [];
        $answer = 'Yours: '.url('/jobs/5').'. Not this one: "'.url('/jobs/99').'".';
        $unmatched = Assistant::unmatchedLinks($answer, ['{"link":"'.url('/jobs/5').'"}']);
        Telegram::reply('42', Telegram::unverifiedAsPaths($answer, $unmatched));
        $this->assertSame(['Open the job' => url('/jobs/5')], self::linkButtons($this->sent('sendMessage')[0]));
    }

    /** The words under a photo or file (its caption) lose their links the same way, though nothing sends one today. */
    public function test_a_caption_loses_its_links_too(): void
    {
        Telegram::api('sendPhoto', ['chat_id' => '42', 'photo' => 'x', 'caption' => 'Your receipt: '.url('/documents/4')]);

        $photo = $this->calls[0]['data'];
        $this->assertSame('Your receipt.', $photo['caption']);
        $this->assertSame(['Open the document' => url('/documents/4')], self::linkButtons($photo));
    }

    /** Runs $script in node with `todo` (resources/js/lib/todo.ts, bundled) and `out(value)`; returns what it gave out. */
    private function node(string $script): mixed
    {
        $probe = new Process(['node', '-e', 'require.resolve("esbuild", { paths: [process.argv[1]] })', base_path()]);
        $probe->run();
        if (! $probe->isSuccessful()) {
            $this->markTestSkipped('node and the installed node modules are needed to run the page code.');
        }
        $dir = sys_get_temp_dir().'/links-'.bin2hex(random_bytes(6));
        mkdir($dir);
        file_put_contents("$dir/run.mjs", <<<'JS'
            import fs from 'node:fs';
            import path from 'node:path';
            import { createRequire } from 'node:module';
            import { pathToFileURL } from 'node:url';

            const [, , root, dir] = process.argv;
            const { buildSync } = createRequire(path.join(root, 'package.json'))('esbuild');
            fs.writeFileSync(path.join(dir, 'inertia.mjs'), 'export const router = { on: () => () => {}, post() {}, visit() {} };');
            buildSync({ entryPoints: [path.join(root, 'resources/js/lib/todo.ts')], bundle: true, format: 'esm', platform: 'node',
                alias: { '@inertiajs/react': path.join(dir, 'inertia.mjs') },
                outfile: path.join(dir, 'todo.mjs'), tsconfig: path.join(root, 'tsconfig.json'), logLevel: 'silent' });
            const todo = await import(pathToFileURL(path.join(dir, 'todo.mjs')).href);
            const out = (value) => process.stdout.write(JSON.stringify(value));
            JS."\n".$script."\n");
        $run = new Process(['node', '--no-warnings', "$dir/run.mjs", base_path(), $dir]);
        $run->run();
        array_map('unlink', glob("$dir/*"));
        rmdir($dir);
        $this->assertTrue($run->isSuccessful(), $run->getErrorOutput());

        return json_decode(trim($run->getOutput()), true);
    }
}
