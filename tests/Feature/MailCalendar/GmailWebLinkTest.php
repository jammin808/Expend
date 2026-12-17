<?php

namespace Tests\Feature\MailCalendar;

use App\Domain\Gmail\GmailClient;
use App\Domain\Telegram\Telegram;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Stage M, third round: Open in Gmail opens the account Expend reads (/mail/u/<address>/), not whichever account the
 * browser signed in first (/mail/u/0/). A Telegram button names no account: the chat never holds an email address.
 */
class GmailWebLinkTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_gmail_link_names_the_account_expend_reads(): void
    {
        Setting::put('gmail_account', 'Alex.Smith+work@Example.test');
        $this->assertSame('alex.smith+work@example.test', GmailClient::account());
        $this->assertSame('https://mail.google.com/mail/u/alex.smith%2Bwork@example.test/#all/18c2f0a1b2', GmailClient::webLink('18c2f0a1b2'));
        $this->assertSame('https://mail.google.com/mail/u/alex.smith%2Bwork@example.test/#drafts', GmailClient::webLink());

        // No account known (an old connection): the first signed-in account, as before.
        Setting::put('gmail_account', null);
        $this->assertNull(GmailClient::account());
        $this->assertSame('https://mail.google.com/mail/u/0/#all/18c2f0a1b2', GmailClient::webLink('18c2f0a1b2'));
    }

    public function test_a_telegram_button_to_gmail_names_no_account(): void
    {
        $this->assertSame('https://mail.google.com/mail/u/0/#all/t1', GmailClient::chatLink('https://mail.google.com/mail/u/alex@example.test/#all/t1'));
        $this->assertSame('https://mail.google.com/mail/u/0/#drafts', GmailClient::chatLink('https://mail.google.com/mail/u/0/#drafts'));
        $this->assertSame('https://expend.example.test/invoices/4', GmailClient::chatLink('https://expend.example.test/invoices/4'));

        Setting::put('telegram_bot_token', '123:abc');
        Setting::put('telegram_chat_id', '42');
        Setting::put('gmail_account', 'alex@example.test');
        Http::preventStrayRequests();
        $sent = [];
        Http::fake(['api.telegram.org/*' => function (Request $r) use (&$sent) {
            $sent[] = $r->data();

            return Http::response(['ok' => true, 'result' => ['message_id' => 1]]);
        }]);

        $this->assertTrue(Telegram::notify('Acme Events replied about INV-0042.', [['text' => 'Open in Gmail', 'url' => GmailClient::webLink('tINV')]]));

        $this->assertCount(1, $sent);
        $this->assertSame('https://mail.google.com/mail/u/0/#all/tINV', $sent[0]['reply_markup']['inline_keyboard'][0][0]['url']);
        $this->assertStringNotContainsString('@', json_encode($sent[0]));
    }

    // Fourth round: when Telegram refuses the buttons, the message goes again with its links in the words; a Gmail link
    // there names no account either.
    public function test_a_gmail_link_in_the_words_of_a_message_sent_again_names_no_account(): void
    {
        Setting::put('telegram_bot_token', '123:abc');
        Setting::put('telegram_chat_id', '42');
        Setting::put('gmail_account', 'alex@example.test');
        Http::preventStrayRequests();
        $sent = [];
        Http::fake(['api.telegram.org/*' => function (Request $r) use (&$sent) {
            $sent[] = $r->data();

            return count($sent) === 1
                ? Http::response(['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: BUTTON_URL_INVALID'], 400)
                : Http::response(['ok' => true, 'result' => ['message_id' => 2]]);
        }]);

        Telegram::api('sendMessage', ['chat_id' => '42', 'text' => 'Acme Events replied about INV-0042: '.GmailClient::webLink('tA')],
            [['text' => 'Open in Gmail', 'url' => GmailClient::webLink('tINV')]]);

        $this->assertCount(2, $sent);
        $this->assertArrayNotHasKey('reply_markup', $sent[1]);
        $this->assertSame("Acme Events replied about INV-0042: https://mail.google.com/mail/u/0/#all/tA\nhttps://mail.google.com/mail/u/0/#all/tINV", $sent[1]['text']);
        $this->assertStringNotContainsString('@', json_encode($sent));
    }
}
