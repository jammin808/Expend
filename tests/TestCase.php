<?php

namespace Tests;

use App\Domain\Matching\OwnAccounts;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        OwnAccounts::flush(); // a cache that lasts one request (or one queue job) in the app, but would last the whole run here
    }

    protected function tearDown(): void
    {
        if (isset($this->app)) {
            $this->assertSame([], $this->bareTelegramLinks(), 'A bare link to this site in what was sent to Telegram');
        }
        parent::tearDown();
    }

    /**
     * Telegram never shows a bare link to this site (App\Domain\Telegram\Links): every text a test sent to it (a message,
     * a message changed in place, a button's toast, a caption) is checked after the test, whatever the test is about
     * (since the test's last Http::fake(), which starts the record again). The one exception is a message sent again,
     * without link buttons, right after Telegram refused the same kind of message with buttons (JobFinishedNudges' plain
     * text, or the retry in Telegram::api()), where the link in the words is the only way left to get you there.
     *
     * @return list<string> "method: text" for each text sent with a bare link in it
     */
    protected function bareTelegramLinks(): array
    {
        $site = '~'.preg_quote(rtrim(url('/'), '/'), '~').'(?:[/?#\s]|$)~';
        $methods = ['sendMessage', 'editMessageText', 'answerCallbackQuery', 'sendPhoto', 'sendDocument', 'sendVideo', 'sendAnimation', 'sendAudio', 'sendVoice', 'editMessageCaption'];
        $bare = [];
        $refused = null; // the method of the last request, when Telegram refused it with buttons on it
        foreach (Http::recorded(fn (Request $r) => str_contains($r->url(), 'api.telegram.org/bot')) as [$request, $response]) {
            $method = basename((string) parse_url($request->url(), PHP_URL_PATH));
            $data = $request->data();
            $links = collect($data['reply_markup']['inline_keyboard'] ?? [])->flatten(1)->contains(fn ($b) => is_array($b) && isset($b['url']));
            $retry = $refused === $method && ! $links;
            foreach (['text', 'caption'] as $field) {
                $text = $data[$field] ?? null;
                if (! $retry && is_string($text) && in_array($method, $methods, true) && preg_match($site, $text) === 1) {
                    $bare[] = $method.': '.$text;
                }
            }
            $ok = $response instanceof Response && ($response->json('ok') ?? false);
            $refused = ! $ok && isset($data['reply_markup']['inline_keyboard']) ? $method : null;
        }

        return $bare;
    }
}
