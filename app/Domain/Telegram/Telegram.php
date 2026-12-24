<?php

namespace App\Domain\Telegram;

use App\Domain\Ai\Assistant;
use App\Domain\Documents\AiConfig;
use App\Domain\Documents\DocumentIntake;
use App\Domain\Gmail\GmailClient;
use App\Domain\Intel\AuditContext;
use App\Domain\Intel\ToDoOnly;
use App\Domain\Jobs\OpportunityRules;
use App\Domain\Quick\QuickEntries;
use App\Domain\Quick\QuickTelegram;
use App\Domain\Quick\QuickText;
use App\Domain\Statements\StatementAccount;
use App\Domain\Statements\StatementAiReader;
use App\Domain\Statements\StatementImport;
use App\Domain\Statements\StatementReads;
use App\Domain\Todo\ChangedSince;
use App\Domain\Todo\Dismissals;
use App\Domain\Todo\FindingsRegistry;
use App\Domain\Todo\Fingerprints;
use App\Domain\Todo\TodoActions;
use App\Domain\Todo\TodoList;
use App\Jobs\ReadDocument;
use App\Models\Account;
use App\Models\AssistantLog;
use App\Models\Document;
use App\Models\Finding;
use App\Models\Opportunity;
use App\Models\Setting;
use App\Models\StatementRead;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * A private Telegram bot: send it files or photos and they become documents; ask it questions and the
 * assistant answers from your records. Only the one chat you pair with a code from Settings is accepted.
 * A message you forward to it from someone else (a crew booker's "are you free on the 12th?") is kept as a document
 * and read for work it offers, like an email: it's never taken as your instruction.
 */
final class Telegram
{
    public static function token(): ?string
    {
        return Setting::get('telegram_bot_token');
    }

    /**
     * The longest text each way of sending words takes, cut after its links are taken out (Links): a message (reply()
     * sends a longer one in parts), a message changed in place, and the toast a button press gets.
     */
    public const TEXT_LIMITS = ['sendMessage' => 3900, 'editMessageText' => 4000, 'answerCallbackQuery' => 190];

    /** The same for the words under a photo or file (its caption), which Expend doesn't send today: Telegram's limit. */
    public const CAPTION_LIMITS = ['sendPhoto' => 1024, 'sendDocument' => 1024, 'sendVideo' => 1024, 'sendAnimation' => 1024,
        'sendAudio' => 1024, 'sendVoice' => 1024, 'editMessageCaption' => 1024];

    /**
     * Call the bot API. Every text Expend sends goes through here (sendMessage, editMessageText, answerCallbackQuery,
     * and a caption), so none can show a bare link to this site: its links are taken out of the words (Links::split)
     * and become buttons with words, each on its own row after the message's own buttons, without repeating one already
     * there for the same address; then $links (as Links::split gives them: reply()'s, already taken out of its words, or
     * the ones a pressed message had, pressedLinks()). A toast can't hold a button, so there the link only goes (the
     * message the press changes gets it). When Telegram refuses a message because of those buttons, it's sent again as
     * it was written, links and all (with $links each on a line of its own): the only way left to get you there (as
     * JobFinishedNudges' plain-text message, sendPlain()).
     *
     * @param  list<array{url: string, text: string}>  $links
     */
    public static function api(string $method, array $params = [], array $links = []): array
    {
        [$field, $limit] = self::wordsOf($method);
        if ($field === null || ! is_string($params[$field] ?? null)) {
            return self::post($method, $params);
        }
        $written = $params;
        $extra = array_column(array_filter($links, fn (array $l) => ! str_contains($params[$field], $l['url'])), 'url');
        if ($extra !== []) {
            $written[$field] = implode("\n", array_filter([rtrim($params[$field]), ...array_unique($extra)], fn (string $l) => $l !== ''));
        }
        $params = self::withLinkButtons($method, $params, $links);
        $sent = self::post($method, $params);
        $added = ($params['reply_markup'] ?? null) !== ($written['reply_markup'] ?? null);
        if ($added && ! ($sent['ok'] ?? false) && preg_match('/url|button|keyboard/i', (string) ($sent['description'] ?? '')) === 1) {
            return self::post($method, [$field => mb_substr($written[$field], 0, $limit)] + $written);
        }

        return $sent;
    }

    /**
     * A message sent exactly as written, its links left in the words: only for one sent again as plain text because
     * Telegram refused its buttons (JobFinishedNudges), where a link in the words is the only way to get you there.
     */
    public static function sendPlain(string|int $chatId, string $text): bool
    {
        return (bool) (self::post('sendMessage', ['chat_id' => $chatId, 'text' => mb_substr($text, 0, self::TEXT_LIMITS['sendMessage']), 'disable_web_page_preview' => true])['ok'] ?? false);
    }

    /**
     * A text's links to this site (or Gmail) out of its words and on buttons (api()), then $links: for a toast, only out
     * of its words. The words are cut to their limit afterwards, so a cut never splits a link.
     *
     * @param  list<array{url: string, text: string}>  $links
     */
    public static function withLinkButtons(string $method, array $params, array $links = []): array
    {
        [$field, $limit] = self::wordsOf($method);
        if ($field === null) {
            return $params;
        }
        $split = Links::split((string) ($params[$field] ?? ''));
        $all = [];
        foreach ([...$split['links'], ...$links] as $link) {
            $all[$link['url']] ??= $link;
        }
        // A message that was only a link still says where it goes.
        $text = $split['text'] !== '' ? $split['text'] : implode(' · ', array_column($all, 'text'));
        $params[$field] = mb_substr($text, 0, $limit);
        $markup = $params['reply_markup'] ?? null;
        if ($method === 'answerCallbackQuery' || $all === [] || ($markup !== null && ! isset($markup['inline_keyboard']))) {
            return $params;
        }
        $keyboard = $markup['inline_keyboard'] ?? [];
        $there = array_filter(array_column(array_merge([], ...array_values($keyboard)), 'url'));
        foreach ($all as $link) {
            if (! in_array($link['url'], $there, true)) {
                $keyboard[] = [['text' => $link['text'], 'url' => $link['url']]];
                $there[] = $link['url'];
            }
        }
        $params['reply_markup'] = ['inline_keyboard' => $keyboard];

        return $params;
    }

    /** Which field of a call holds words (text or caption) and the longest they may be, or [null, 0] for none. */
    private static function wordsOf(string $method): array
    {
        return match (true) {
            isset(self::TEXT_LIMITS[$method]) => ['text', self::TEXT_LIMITS[$method]],
            isset(self::CAPTION_LIMITS[$method]) => ['caption', self::CAPTION_LIMITS[$method]],
            default => [null, 0],
        };
    }

    /**
     * The link buttons on the message a press was made on (Telegram sends its keyboard with the press), for the message
     * the press changes to keep: a press never takes away the way to the page it's about (an alert's "Open the
     * invoice", whose address is no longer in its words). Only links to this site or Gmail, each address once.
     *
     * @return list<array{url: string, text: string}>
     */
    public static function pressedLinks(array $query): array
    {
        $links = [];
        foreach ((array) ($query['message']['reply_markup']['inline_keyboard'] ?? []) as $row) {
            foreach ((array) $row as $b) {
                $url = is_array($b) ? ($b['url'] ?? null) : null;
                if (is_string($url) && Links::ours($url)) {
                    $words = is_string($b['text'] ?? null) && trim($b['text']) !== '' ? $b['text'] : Links::words($url);
                    $links[$url] ??= ['url' => $url, 'text' => mb_substr($words, 0, 64)];
                }
            }
        }

        return array_values($links);
    }

    /** How long a call to the bot API waits for Telegram's answer, at most (seconds). */
    public const TIMEOUT = 20;

    /** The least time a call needs inside within(): with less left, it isn't sent (seconds). */
    public const LEAST_SECONDS = 6;

    /** While set (within(): the hourly Gmail check, a PO search): no call to Telegram waits past it. */
    private static ?CarbonImmutable $until = null;

    /**
     * Run $work with every call to Telegram in it kept within $until, as GoogleAuth::within() does for Google: each call
     * waits at most the time left (less a second), and none is sent with under 6 seconds left; it answers "not sent"
     * then, so whatever was to be said waits for the next run (a "PO found" is only noted once Telegram took it).
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    public static function within(CarbonInterface $until, callable $work): mixed
    {
        $was = self::$until;
        $until = CarbonImmutable::instance($until);
        self::$until = $was !== null && $was->lessThan($until) ? $was : $until;
        try {
            return $work();
        } finally {
            self::$until = $was;
        }
    }

    /** Whether a call to Telegram can be made now (always, outside within()). */
    public static function hasTime(): bool
    {
        return self::wait() !== null;
    }

    /** How long the next call may wait (seconds), or null when there's too little time left inside within(). */
    private static function wait(): ?int
    {
        if (self::$until === null) {
            return self::TIMEOUT;
        }
        $left = (self::$until->getPreciseTimestamp(3) - CarbonImmutable::now()->getPreciseTimestamp(3)) / 1000;

        return $left < self::LEAST_SECONDS ? null : min(self::TIMEOUT, (int) floor($left) - 1);
    }

    /** The bot API itself: only api() and sendPlain() call it. */
    private static function post(string $method, array $params): array
    {
        $token = self::token();
        if (! $token) {
            return ['ok' => false, 'description' => 'No bot token'];
        }
        $timeout = self::wait();
        if ($timeout === null) {
            return ['ok' => false, 'description' => 'Not sent: no time left in this run'];
        }
        // An "Open in Gmail" button names no account, and nor does a Gmail link in the words (a message sent again
        // without its buttons): the chat never holds an email address (GmailClient::chatLink).
        [$field] = self::wordsOf($method);
        if ($field !== null && is_string($params[$field] ?? null) && str_contains($params[$field], 'mail.google.com')) {
            $params[$field] = GmailClient::chatLink($params[$field]);
        }
        foreach ((array) ($params['reply_markup']['inline_keyboard'] ?? []) as $r => $row) {
            foreach ((array) $row as $b => $button) {
                if (is_array($button) && is_string($button['url'] ?? null)) {
                    $params['reply_markup']['inline_keyboard'][$r][$b]['url'] = GmailClient::chatLink($button['url']);
                }
            }
        }

        return Http::timeout($timeout)->asJson()->post("https://api.telegram.org/bot{$token}/{$method}", $params)->json() ?? ['ok' => false];
    }

    /** Point Telegram at this site and require a secret header on every delivery. */
    public static function connect(string $webhookUrl): array
    {
        $secret = Str::random(48);
        Setting::put('telegram_webhook_secret', $secret);
        Setting::put('telegram_pairing_code', strtoupper(Str::random(8)));

        return self::api('setWebhook', ['url' => $webhookUrl, 'secret_token' => $secret, 'allowed_updates' => ['message', 'callback_query'], 'drop_pending_updates' => true]);
    }

    /** Let the bot receive button presses too (bots connected before buttons existed only received messages). */
    public static function allowButtons(): bool
    {
        $secret = Setting::get('telegram_webhook_secret');
        if (! self::token() || ! $secret || Setting::get('telegram_buttons_on')) {
            return (bool) Setting::get('telegram_buttons_on');
        }
        $ok = (bool) (self::api('setWebhook', ['url' => url('/hooks/telegram'), 'secret_token' => $secret, 'allowed_updates' => ['message', 'callback_query']])['ok'] ?? false);
        Setting::put('telegram_buttons_on', $ok);

        return $ok;
    }

    /** Telegram's limit on a button's data, in bytes. */
    public const CALLBACK_BYTES = 64;

    /** Where "Open in Gmail" goes: your Gmail on the web (a link button may open it, besides this site). */
    public const GMAIL = 'https://mail.google.com/';

    /**
     * A to-do item's actions as Telegram buttons: [label, code, id], or a link for an action that only opens a page
     * (TodoList::link()).
     *
     * @param  list<array<string, mixed>>  $actions
     * @return list<array>
     */
    public static function actionButtons(array $actions): array
    {
        return array_map(fn (array $a) => ($a['code'] ?? null) === 'link'
            ? ['url' => str_starts_with((string) $a['href'], 'http') ? (string) $a['href'] : url((string) $a['href']), 'text' => (string) $a['label']]
            : [$a['label'], $a['code'], $a['id']], $actions);
    }

    /**
     * Send a message with buttons. Each button is [label, todo action code, id]; $more is a second row (a finding's
     * Snooze a week and Not relevant, under its own actions).
     */
    public static function sendWithButtons(string|int $chatId, string $text, array $buttons, array $more = []): bool
    {
        $rows = array_values(array_filter([self::buttons($buttons), self::buttons($more)]));
        if ($rows) {
            // A bot paired before buttons existed only gets messages: make sure presses on these will arrive.
            self::allowButtons();
        }

        return (bool) (self::api('sendMessage', ['chat_id' => $chatId, 'text' => $text, 'disable_web_page_preview' => true]
            + ($rows ? ['reply_markup' => ['inline_keyboard' => $rows]] : []))['ok'] ?? false);
    }

    /**
     * Send a message with several rows of buttons (each row as sendWithButtons() takes one: [label, code, id], or
     * ['url' => …, 'text' => …] for a link to this site), and return its message_id, or null when Telegram didn't take it.
     *
     * @param  list<list<array>>  $rows
     */
    public static function sendWithButtonsId(string|int $chatId, string $text, array $rows): ?int
    {
        $keyboard = self::keyboard($rows);
        if ($keyboard) {
            self::allowButtons();
        }
        $sent = self::api('sendMessage', ['chat_id' => $chatId, 'text' => $text, 'disable_web_page_preview' => true]
            + ($keyboard ? ['reply_markup' => ['inline_keyboard' => $keyboard]] : []));

        return ($sent['ok'] ?? false) && is_numeric($sent['result']['message_id'] ?? null) ? (int) $sent['result']['message_id'] : null;
    }

    /**
     * Send a message with several rows of buttons (as sendWithButtonsId() takes them): whether Telegram took it.
     *
     * @param  list<list<array>>  $rows
     */
    public static function sendRows(string|int $chatId, string $text, array $rows): bool
    {
        $keyboard = self::keyboard($rows);
        if (collect($keyboard)->flatten(1)->contains(fn ($b) => isset($b['callback_data']))) {
            self::allowButtons();
        }

        return (bool) (self::api('sendMessage', ['chat_id' => $chatId, 'text' => $text, 'disable_web_page_preview' => true]
            + ($keyboard ? ['reply_markup' => ['inline_keyboard' => $keyboard]] : []))['ok'] ?? false);
    }

    /**
     * Rows of buttons as Telegram takes them (an inline keyboard), each button bound to what it acts on now.
     *
     * @param  list<list<array>>  $rows
     * @return list<list<array<string, string>>>
     */
    public static function keyboard(array $rows): array
    {
        return array_values(array_filter(array_map(fn (array $row) => self::buttons($row), $rows)));
    }

    /**
     * A message from the nightly cycle to your paired chat: the morning report, or an alert (with a finding's buttons
     * when given, as sendWithButtons() takes them). Nothing is sent when Telegram isn't paired.
     *
     * @return bool whether Telegram took it
     */
    public static function notify(string $text, array $buttons = [], array $more = []): bool
    {
        $chat = Setting::get('telegram_chat_id');
        if (! $chat || ! self::token()) {
            return false;
        }
        try {
            return self::sendWithButtons($chat, $text, $buttons, $more);
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }

    /**
     * A row of buttons, each [label, todo action code, id], as Telegram takes them: data t|code|id|fp, within 64 bytes
     * (callbackData()). A button whose data wouldn't fit is left out rather than cut: a cut id would act on something else.
     */
    private static function buttons(array $buttons): array
    {
        $row = [];
        foreach ($buttons as $b) {
            if (isset($b['url'])) {
                // A link (Open in Expend, Open in Gmail): only to this site, or to your Gmail.
                if (is_string($b['url']) && Links::ours($b['url'])) {
                    $row[] = ['text' => (string) ($b['text'] ?? 'Open in Expend'), 'url' => $b['url']];
                }

                continue;
            }
            $data = self::callbackData($b[1], (string) $b[2]);
            if ($data === null) {
                report(new \LengthException("A Telegram button for {$b[1]} doesn’t fit in ".self::CALLBACK_BYTES.' bytes, so it was left out.'));

                continue;
            }
            $row[] = ['text' => $b[0], 'callback_data' => $data];
        }

        return $row;
    }

    /**
     * A button's data: t|code|id, and for an action that decides something, |fp: the fingerprint of the state it's offered
     * on (Todo\Fingerprints), so a press on something that has changed since is refused. Null when it wouldn't fit in
     * Telegram's 64 bytes.
     */
    public static function callbackData(string $code, string $id): ?string
    {
        $fp = Fingerprints::of($code, $id);
        $data = 't|'.$code.'|'.$id.($fp !== null ? '|'.$fp : '');

        return strlen($data) <= self::CALLBACK_BYTES ? $data : null;
    }

    /**
     * The buttons that hide a finding from the chat: Snooze a week, and Not relevant (which asks why: reasonButtons()),
     * by the finding's id (fnd_snooze, fnd_dismiss). None for an item that isn't a finding; no Not relevant for one
     * that can only be snoozed.
     *
     * @return list<array{0:string, 1:string, 2:string}>
     */
    public static function findingButtons(array $item, ?int $findingId): array
    {
        if ($findingId === null) {
            return [];
        }

        return array_values(array_filter([
            ['Snooze a week', 'fnd_snooze', $findingId.':later'],
            ($item['snooze_only'] ?? false) ? null : ['Not relevant…', 'fnd_dismiss', (string) $findingId],
        ]));
    }

    /** The reasons offered after Not relevant…, two to a row. */
    public static function reasonButtons(Finding $finding): array
    {
        $buttons = [];
        foreach (Dismissals::reasonsFor($finding->code) as $reason => $label) {
            if (($data = self::callbackData('fnd_dismiss', $finding->id.':'.$reason)) !== null) {
                $buttons[] = ['text' => $label, 'callback_data' => $data];
            }
        }

        return array_chunk($buttons, 2);
    }

    /**
     * The to-do list as a few messages: a summary, then the most urgent items, each with its one-tap buttons.
     *
     * @return int items sent
     */
    public static function sendTodo(string|int $chatId, int $max = 8): int
    {
        // The findings brought up to date with the list first (when anything it's made from has changed since the
        // last run: a snooze that's ended, a new statement), so a finding new since then has its buttons and each
        // finding's recorded state agrees with what's sent.
        FindingsRegistry::refresh();
        $list = self::forTelegram(TodoList::build(5));
        if ($list['total'] === 0) {
            self::reply($chatId, 'Nothing needs you this week. 👍');

            return 0;
        }
        $summary = collect($list['counts'])->map(fn ($n, $g) => '• '.$n.' '.mb_strtolower(TodoList::GROUPS[$g]))->implode("\n");
        self::reply($chatId, "This week: {$list['total']} ".($list['total'] === 1 ? 'thing needs' : 'things need')." you.\n{$summary}\n\nThe most urgent below; everything is on the to-do list: ".url('/todo'));
        $items = array_slice($list['items'], 0, $max);
        // Findings (not routine items) can be snoozed or set aside from the chat, by the finding's id.
        $findings = Finding::query()->whereIn('key', array_column($items, 'key') ?: [''])->pluck('id', 'key');
        $sent = 0;
        foreach ($items as $item) {
            // In the item's own currency (an invoice in euros, a stay booked in dollars), in hundredths of it whatever
            // the currency, as invoices and bookings are kept. A payment's detail says how it was paid
            // (TodoList::howPaid): the time, account, card, place and the currency it was paid in.
            $amount = isset($item['amount']) && $item['amount'] !== null ? ' ('.Money::format($item['amount'], $item['currency'] ?? 'GBP').')' : '';
            self::sendWithButtons($chatId, $item['title'].$amount.($item['detail'] ? "\n".$item['detail'] : ''),
                self::actionButtons($item['actions']), self::findingButtons($item, $findings[$item['key']] ?? null));
            $sent++;
        }

        return $sent;
    }

    /**
     * The to-do list without what never goes to Telegram (Intel\ToDoOnly): its groups' counts, and the items of its
     * codes (counted off their group for those listed).
     */
    private static function forTelegram(array $list): array
    {
        $kept = [];
        foreach ($list['items'] as $item) {
            if (ToDoOnly::onTelegram($item)) {
                $kept[] = $item;
            } elseif (isset($item['group'], $list['counts'][$item['group']]) && ! in_array($item['group'], ToDoOnly::groups(), true)) {
                $list['counts'][$item['group']]--;
            }
        }
        $list['counts'] = array_filter(array_diff_key($list['counts'], array_flip(ToDoOnly::groups())), fn ($n) => $n > 0);

        return ['items' => $kept, 'counts' => $list['counts'], 'total' => array_sum($list['counts'])] + $list;
    }

    /**
     * The alarm when the nightly check finds the audit log altered (ledger:verify-audit), sent at once to your paired
     * chat. It says only what was found and where to look: no amounts, names or account details.
     *
     * @param  array{checked:int, broken_at:int|null}  $result  AuditLog::verify()'s
     * @return bool whether Telegram took it
     */
    public static function auditAlarm(array $result): bool
    {
        $chat = Setting::get('telegram_chat_id');
        if (! $chat || ! self::token()) {
            return false;
        }
        try {
            $sent = self::api('sendMessage', ['chat_id' => $chat, 'disable_web_page_preview' => true,
                'text' => '⚠ Expend’s nightly check found the audit log altered: event '.($result['broken_at'] ?? '?').' doesn’t follow on from the '.$result['checked']
                    .' before it, so something changed the records outside the app. Nothing was changed because of it. Compare the records with a backup before you lock or file a year: '.url('/todo')]);
        } catch (Throwable $e) {
            report($e);

            return false;
        }

        return (bool) ($sent['ok'] ?? false);
    }

    /**
     * A button press: only from your paired chat, and only the to-do actions. Its data is t|code|id|fp: a button that
     * decides something carries the fingerprint of what it was offered on, and is refused when that has changed since
     * ("This has changed since this message, so nothing was done: check it on the to-do list.", with its button). An
     * old button without one (t|code|id) still works for what decides nothing (a re-check, or "Not relevant…" asking
     * why); for anything else it's refused, with the same advice.
     */
    public static function handleButton(array $query, TodoActions $actions): void
    {
        $chatId = (string) ($query['message']['chat']['id'] ?? '');
        $paired = (string) Setting::get('telegram_chat_id');
        if (! $paired || ! hash_equals($paired, $chatId)) {
            self::api('answerCallbackQuery', ['callback_query_id' => $query['id'] ?? '', 'text' => 'Not allowed.']);

            return;
        }
        [$tag, $code, $id, $fp] = explode('|', (string) ($query['data'] ?? ''), 4) + [null, null, null, null];
        if ($tag !== 't' || ! in_array($code, TodoActions::CODES, true) || $id === null || $id === '' || ($fp !== null && ! preg_match('/^[0-9a-f]{6}$/', $fp))) {
            self::api('answerCallbackQuery', ['callback_query_id' => $query['id'] ?? '', 'text' => 'Unknown button.']);

            return;
        }
        if ($fp === null && Fingerprints::decides($code, $id)) {
            // From a message sent before buttons were bound to what they showed: it may be about something changed since.
            self::api('answerCallbackQuery', ['callback_query_id' => $query['id'] ?? '', 'text' => self::changedText()]);

            return;
        }
        // Not relevant… asks why first: the reasons replace the buttons, and the one you press does it.
        if ($code === 'fnd_dismiss' && ctype_digit($id)) {
            // Gone or set aside now, as the list reads it (not the state recorded at the last findings run).
            $finding = Finding::query()->find((int) $id);
            if (! $finding || ! TodoActions::stillShown($finding, false)) {
                self::api('answerCallbackQuery', ['callback_query_id' => $query['id'] ?? '', 'text' => 'Already dealt with.']);

                return;
            }
            self::api('answerCallbackQuery', ['callback_query_id' => $query['id'] ?? '', 'text' => 'Why isn’t it relevant?']);
            // The message's links stay under the reasons (an alert's Open the invoice), as the press's answer keeps them.
            $kept = array_map(fn (array $l) => [['text' => $l['text'], 'url' => $l['url']]], self::pressedLinks($query));
            self::api('editMessageReplyMarkup', ['chat_id' => $chatId, 'message_id' => $query['message']['message_id'] ?? 0,
                'reply_markup' => ['inline_keyboard' => [...self::reasonButtons($finding), ...$kept]]]);

            return;
        }
        // Expenses from your phone and texted here: their buttons redraw the message themselves (Change…, None of these).
        if ($code === 'qx') {
            app(QuickTelegram::class)->press($query, $id, $fp);

            return;
        }
        // Presses wait for the queue (up to a minute), so a second tap on the same button is likely: do it once.
        // The actions themselves also check the item still needs doing, for old buttons on other messages.
        $press = 'telegram_press:'.$chatId.':'.($query['message']['message_id'] ?? 0).':'.$query['data'];
        if (! Cache::add($press, '', now()->addMinutes(10))) {
            // The same answer as the first press, without doing it again.
            $earlier = (string) Cache::get($press);
            self::api('answerCallbackQuery', ['callback_query_id' => $query['id'] ?? '', 'text' => $earlier !== '' ? $earlier : 'Already on it.']);

            return;
        }
        // When the message was sent, so a reminder sent since then makes this press a repeat (and one sent before
        // it, such as last week's, doesn't).
        $offeredAt = is_numeric($query['message']['date'] ?? null) ? Carbon::createFromTimestamp((int) $query['message']['date']) : null;
        try {
            // Your tap, from Telegram: recorded as yours, with where it came from.
            $result = '✓ '.AuditContext::with('you', fn () => $actions->run($code, $id, $offeredAt, $fp), 'telegram');
            Cache::put($press, $result, now()->addMinutes(10));
        } catch (ModelNotFoundException) {
            $result = 'Already dealt with.';
            Cache::put($press, $result, now()->addMinutes(10));
        } catch (ChangedSince) {
            // Nothing was done: the same answer to a second press, which would be refused the same way.
            $result = '⚠ '.self::changedText();
            Cache::put($press, $result, now()->addMinutes(10));
        } catch (Throwable $e) {
            $result = '⚠ '.$e->getMessage();
            Cache::forget($press); // didn't happen: pressing again (once it's sorted out) tries again
        }
        TodoList::forget();
        // The toast: its words only (a link in them goes; the message below gets its button).
        self::api('answerCallbackQuery', ['callback_query_id' => $query['id'] ?? '', 'text' => $result]);
        // What to offer next, after a press that did something: a link to what it made, and Undo (TodoActions::followUp),
        // each bound to what the press left. Otherwise the press buttons go, as a press can't be made twice. Either way
        // a link in the answer ("…open it in the Inbox") stays as its button (api()), a refusal's included, and so do
        // the message's own links (pressedLinks(): an alert's Open the invoice, no longer in its words).
        $next = str_starts_with($result, '✓ ') ? self::keyboard(array_map(fn (array $b) => [$b], self::followUpButtons($code, $id))) : [];
        self::api('editMessageText', [
            'chat_id' => $chatId, 'message_id' => $query['message']['message_id'] ?? 0,
            'text' => ($query['message']['text'] ?? '')."\n\n".$result, 'disable_web_page_preview' => true,
        ] + ($next !== [] ? ['reply_markup' => ['inline_keyboard' => self::rows($next)]] : []), self::pressedLinks($query));
    }

    /** A press's follow-up buttons; nothing when working them out goes wrong (the press itself is done). */
    private static function followUpButtons(string $code, string $id): array
    {
        try {
            return TodoActions::followUp($code, $id);
        } catch (Throwable $e) {
            report($e);

            return [];
        }
    }

    /**
     * Buttons laid out two to a row, a link on a row of its own after them.
     *
     * @param  list<list<array<string, string>>>  $single  one button per row, as keyboard() made them
     * @return list<list<array<string, string>>>
     */
    private static function rows(array $single): array
    {
        $buttons = array_merge(...$single);
        $links = array_values(array_filter($buttons, fn (array $b) => isset($b['url'])));
        $presses = array_values(array_filter($buttons, fn (array $b) => ! isset($b['url'])));

        return [...array_chunk($presses, 2), ...array_map(fn (array $b) => [$b], $links)];
    }

    /**
     * What a press on something changed since it was sent (or on an old button) is told: nothing was done. Its link is
     * the to-do list's button under the message (in a toast, the words alone still say where to look).
     */
    public static function changedText(): string
    {
        return 'This has changed since this message, so nothing was done: check it on the to-do list. '.url('/todo');
    }

    /**
     * Send words, in parts when they're longer than a message takes. Their links to this site become buttons under the
     * last part: the words are split first, and the links (with their words) go to api() with the last part, which
     * makes them buttons (or, if Telegram refuses those, writes them under its words as they are).
     */
    public static function reply(string|int $chatId, string $text): void
    {
        $split = Links::split($text);
        $chunks = mb_str_split($split['text'], self::TEXT_LIMITS['sendMessage']) ?: [''];
        $last = array_key_last($chunks);
        foreach ($chunks as $n => $chunk) {
            self::api('sendMessage', ['chat_id' => $chatId, 'text' => $chunk, 'disable_web_page_preview' => true], $n === $last ? $split['links'] : []);
        }
    }

    public static function handle(array $update, DocumentIntake $intake, Assistant $assistant): void
    {
        if (isset($update['callback_query'])) {
            self::handleButton($update['callback_query'], app(TodoActions::class));

            return;
        }
        $message = $update['message'] ?? null;
        if (! $message) {
            return;
        }
        $chatId = (string) ($message['chat']['id'] ?? '');
        $text = trim((string) ($message['text'] ?? $message['caption'] ?? ''));
        $paired = (string) Setting::get('telegram_chat_id');

        if (! $paired) {
            $code = Setting::get('telegram_pairing_code');
            if ($code && preg_match('/^\/start\s+(\S+)/', $text, $m) && hash_equals($code, strtoupper($m[1])) && ($message['chat']['type'] ?? '') === 'private') {
                Setting::put('telegram_chat_id', $chatId);
                Setting::put('telegram_pairing_code', null);
                self::rememberUsername();
                self::reply($chatId, 'Paired. Send me POs, job invites, production packs, receipts or photos, or ask me anything about your jobs and money.');
            }

            return;
        }
        if (! hash_equals($paired, $chatId)) {
            return; // ignore everyone else, silently
        }

        try {
            if ($file = self::fileOf($message)) {
                $info = self::api('getFile', ['file_id' => $file['id']]);
                $path = $info['result']['file_path'] ?? null;
                if (! $path) {
                    self::reply($chatId, 'I couldn’t download that file (Telegram bots can only fetch files up to 20 MB).');

                    return;
                }
                $contents = Http::timeout(60)->get('https://api.telegram.org/file/bot'.self::token().'/'.$path)->body();
                // A caption that reads as a cost ("£12.50 parking"): a draft holding the photo, with its buttons.
                if ($text !== '' && QuickText::parse($text, now('Europe/London')->startOfDay()->toImmutable(), QuickText::accountNames()) !== null) {
                    $document = $intake->store($contents, $file['name'] ?? basename($path), $file['mime'] ?? null, 'telegram', ['subject' => $text, 'kind' => 'receipt', 'read' => false]);
                    if (app(QuickTelegram::class)->fromCaption($message, $document, $text)) {
                        QuickEntries::queueRead($document);
                    }

                    return; // a draft made now, or made already when this update first came
                }
                $document = $intake->store($contents, $file['name'] ?? basename($path), $file['mime'] ?? null, 'telegram', ['subject' => $text ?: null]);

                if (Setting::get('ai_extraction') !== 'off' && AiConfig::ready()) {
                    self::reply($chatId, "Got {$document->original_name}. Reading it now…");
                    ReadDocument::dispatch($document->id, $chatId);
                } elseif ($document->kind === 'bank_statement' && $document->statementRead) {
                    // Spotted as a bank statement as it came in, and its lines read from its text: no AI needed.
                    self::reply($chatId, self::statementSummary($document->statementRead));
                } else {
                    self::reply($chatId, 'Saved. If it’s a receipt, send the amount and what it was, for example £12.50 parking.');
                }

                return;
            }

            if (self::forwarded($message)) {
                self::reply($chatId, self::takeForwarded($message, $text, $intake));

                return;
            }

            if ($text === '/todo' || mb_strtolower($text) === 'todo' || mb_strtolower($text) === 'to do') {
                self::sendTodo($chatId);

                return;
            }
            if ($text === '' || $text === '/start' || $text === '/help') {
                self::reply($chatId, 'Send a file or photo to add it, text a cost to add it (for example “£12.50 parking Leeds”), send /todo for what needs you (with buttons), or ask a question, for example: “What time is my call on Saturday?”, “Which invoices are overdue?”, “Where am I staying for the Leeds job?”');

                return;
            }
            // A cost ("£12.50 parking Leeds", or a reply to one of its messages): a draft with buttons, never the assistant.
            if (app(QuickTelegram::class)->fromText($message, $text)) {
                return;
            }

            $history = AssistantLog::query()->where('channel', 'telegram')->latest()->limit(3)->get()->reverse()
                ->map(fn ($l) => ['question' => $l->question, 'answer' => (string) $l->answer])->values()->all();
            $answer = $assistant->ask($text, 'telegram', $history);
            $reply = self::unverifiedAsPaths($answer['answer'], $answer['unmatched']);
            $reply .= self::answerWarnings($answer['unmatched'], $answer['notes'] ?? []);
            self::reply($chatId, $reply);
        } catch (Throwable $e) {
            report($e);
            self::reply($chatId, 'Sorry, that didn’t work: '.$e->getMessage());
        }
    }

    /** A message forwarded from someone else (their words, not yours). */
    public static function forwarded(array $message): bool
    {
        return isset($message['forward_origin']) || isset($message['forward_from']) || isset($message['forward_from_chat'])
            || isset($message['forward_sender_name']) || isset($message['forward_date']);
    }

    /**
     * Keep a forwarded message as a document (from whoever wrote it) and look for work it offers: read with AI when
     * that's on (the reply comes when it's read), otherwise spotted by its words. Only ever proposed, never a job.
     */
    private static function takeForwarded(array $message, string $text, DocumentIntake $intake): string
    {
        if ($text === '') {
            return 'There’s no text in that forwarded message to keep.';
        }
        $origin = $message['forward_origin'] ?? [];
        $name = match ($origin['type'] ?? null) {
            'user' => trim(($origin['sender_user']['first_name'] ?? '').' '.($origin['sender_user']['last_name'] ?? '')),
            'hidden_user' => (string) ($origin['sender_user_name'] ?? ''),
            'chat', 'channel' => (string) ($origin['chat']['title'] ?? $origin['sender_chat']['title'] ?? ''),
            default => trim(($message['forward_from']['first_name'] ?? '').' '.($message['forward_from']['last_name'] ?? '')) ?: (string) ($message['forward_sender_name'] ?? ''),
        };
        $name = trim($name) !== '' ? mb_substr(trim($name), 0, 120) : 'someone';
        $when = is_numeric($origin['date'] ?? $message['forward_date'] ?? null) ? Carbon::createFromTimestamp((int) ($origin['date'] ?? $message['forward_date'])) : now();
        // Headed like an email, so the date it was sent isn't read as a day of the work.
        $document = $intake->store("From: {$name} (forwarded in Telegram)\nDate: ".$when->format('j M Y H:i')."\n\n".$text,
            'telegram-forward-'.$when->format('Ymd-His').'.txt', 'text/plain', 'telegram',
            ['from' => $name, 'subject' => 'Forwarded in Telegram from '.$name, 'received_at' => $when]);

        if (Setting::get('ai_extraction') !== 'off' && AiConfig::ready()) {
            ReadDocument::dispatch($document->id, (string) ($message['chat']['id'] ?? ''));

            return 'Kept the message from '.$name.'. Reading it for any work it offers… Nothing is added as a job unless you say so.';
        }
        try {
            $o = app(OpportunityRules::class)->spot($document->fresh());
        } catch (Throwable $e) {
            report($e);
            $o = null;
        }

        return $o
            ? 'Kept the message from '.$name.'. It looks like work: '.$o->title.' ('.mb_strtolower(Opportunity::STATUSES[$o->status] ?? $o->status).'). Check it, and make it a job if you take it: '.url('/opportunities/'.$o->id)
            : 'Kept the message from '.$name.'. Nothing in it looks like work offered: '.url('/documents/'.$document->id);
    }

    /**
     * Lines under an assistant answer: figures and links not found anywhere, then things to check before relying on it.
     * A link to this site among them is named by its path (/jobs/99), so it's never made a button (Links).
     */
    public static function answerWarnings(array $unmatched, array $notes): string
    {
        $out = '';
        if ($unmatched) {
            $named = array_map(fn ($u) => is_string($u) && str_starts_with($u, 'link ') && ($path = Links::path(Links::address(substr($u, 5)) ?? '')) !== null ? 'link '.$path : $u, $unmatched);
            $out .= "\n\n⚠ Not found in your records: ".implode(', ', $named).'. Treat these as unverified.';
        }
        if ($notes) {
            $out .= "\n\nℹ Check before relying on: ".implode('; ', $notes).'.';
        }

        return $out;
    }

    /**
     * An assistant answer with its links to this site that nothing it looked at has (Assistant::unmatchedLinks: "link
     * https://…/jobs/99") written as their paths, wherever they are (in quotes or brackets too): an address it may have
     * made up is never one tap away. They're flagged under it (answerWarnings()).
     *
     * @param  list<string>  $unmatched
     */
    public static function unverifiedAsPaths(string $answer, array $unmatched): string
    {
        $urls = [];
        foreach ($unmatched as $u) {
            if (is_string($u) && str_starts_with($u, 'link ') && ($url = Links::address(substr($u, 5))) !== null) {
                $urls[] = $url;
            }
        }

        return Links::asPaths($answer, $urls);
    }

    /**
     * What the bot says once it has read a document you sent: its summary, then, for a receipt with an amount read
     * from it, the offer to add it ("Add it as an expense? (read from the photo: check the amount)"), or first the
     * question whether it's a receipt you added already. ReadDocument calls this in place of reply(documentSummary()).
     */
    public static function readReply(Document $document, string $chatId): void
    {
        self::reply($chatId, self::documentSummary($document));
        if ($document->status === 'failed' || $document->status === ReadDocument::WAITING) {
            return;
        }
        try {
            app(QuickTelegram::class)->offerRead($document, $chatId);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * What the bot says about a bank or card statement you sent: what it is, how many lines are new, whether it adds
     * up (a card's balances as what you owe), and the link to check and import it. Nothing is imported from Telegram:
     * the press is in the app.
     */
    public static function statementReply(Document $document, StatementRead $read, string $chatId): void
    {
        self::reply($chatId, self::statementSummary($read));
    }

    public static function statementSummary(StatementRead $r): string
    {
        $url = url('/imports/statements/'.$r->document_id);
        $candidates = StatementAccount::candidates($r);
        $account = $candidates['chosen'] ? Account::query()->find($candidates['chosen']) : null;
        $card = $r->isCard();
        $head = 'This looks like a '.($card ? 'credit card' : 'bank').' statement'.($account ? ' for '.$account->name : ($r->bank ? ' from '.$r->bank : ''))
            .($r->account_last4 ? ' ('.($card ? 'card' : 'account').' ending '.$r->account_last4.')' : '').(($period = self::period($r)) ? ', '.$period : '').'.';
        $needs = StatementReads::needs($r);
        if ($needs === 'cannot') {
            return $head.' '.$r->error;
        }
        if ($needs === 'budget') {
            return $head.' '.StatementAiReader::BUDGET_WORDS.' Then press Read with AI in the app: '.$url;
        }
        if ($needs === 'covered') {
            return $head.' You marked it done: everything on it is already in Expend.';
        }
        if ($needs === 'direction') {
            $n = StatementReads::unsure($r);

            return $head.' '.($n === 1 ? 'One line needs' : self::number($n).' lines need').' you to say money in or out. Open it in the app and press Money in or Money out on '
                .($n === 1 ? 'it' : 'each').(StatementReads::aiAllowed() ? ', or press Read with AI there' : '').': '.$url;
        }
        if ($needs === 'ai_read' && ! StatementReads::aiAllowed()) {
            return $head.' Expend couldn’t read its lines from the text, and AI reading is off. Import the CSV from your '.($card ? 'card provider' : 'bank').', or turn AI reading on in Settings: '.url('/settings/integrations');
        }
        if ($needs === 'ai_read') {
            return $head.' Expend couldn’t read its lines from the text. Press Read with AI in the app: '.$url;
        }
        $n = count($r->lines ?? []);
        $lines = $n.' '.($n === 1 ? 'line' : 'lines');
        if (! $account) {
            return $head.' '.$lines.'. Which account is it? Pick it in the app: '.$url;
        }
        $preview = app(StatementImport::class)->preview($r, $account);
        $c = $preview['counts'];
        $counts = $lines.', '.$c['same'].' already in Expend, '.$c['new'].' new.';
        $check = $r->check_status === 'passed'
            ? 'It adds up: '.StatementReads::balanceWords($r).'.'
            : 'It doesn’t add up'.($r->check_notes ? ': '.rtrim($r->check_notes, '.') : '').'. It would be held for you to check.';

        return $head.' '.$counts.' '.$check.' Nothing is imported until you press Import: '.$url;
    }

    /** "Two", "Ten", "12": a small count in words at the start of a sentence. */
    private static function number(int $n): string
    {
        return ['Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine', 'Ten'][$n - 2] ?? (string) $n;
    }

    /** "1–30 Apr 2024", or "29 Mar – 28 Apr 2024". */
    private static function period(StatementRead $r): ?string
    {
        [$a, $b] = [$r->period_start, $r->period_end];
        if (! $a || ! $b) {
            return null;
        }

        return match (true) {
            $a->format('Y-m') === $b->format('Y-m') => $a->format('j').'–'.$b->format('j M Y'),
            $a->format('Y') === $b->format('Y') => $a->format('j M').' – '.$b->format('j M Y'),
            default => $a->format('j M Y').' – '.$b->format('j M Y'),
        };
    }

    /** The bot's @username, kept for the phone's note on iPhone ("share it to @…"): from getMe, once. */
    public static function rememberUsername(): ?string
    {
        try {
            $me = self::api('getMe');
            $name = is_string($me['result']['username'] ?? null) ? $me['result']['username'] : null;
            if ($name !== null) {
                Setting::put('telegram_bot_username', $name);
            }

            return $name;
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    public static function documentSummary(Document $document): string
    {
        if ($document->status === 'failed') {
            return "I saved {$document->original_name} but couldn’t read it: {$document->error}";
        }
        if ($document->status === ReadDocument::WAITING) {
            return "I saved {$document->original_name}. It’s waiting to be read: this month’s AI budget for reading documents is used up for now. "
                .'Expend reads it on its own once there’s room (after the 20th, or next month), or press Read with AI on it: '.url('/documents/'.$document->id);
        }

        $lines = [($document->summary ?: "Read {$document->original_name}.")];
        if ($document->job) {
            $lines[] = 'Linked to: '.$document->job->title.' ('.$document->job->starts_on->format('j M').').';
        } elseif ($new = $document->extraction['new_job'] ?? null) {
            $lines[] = 'Looks like a new job: '.$new['title'].($new['starts_on'] ? ' on '.$new['starts_on'] : '').'. Create it in the app.';
        }
        foreach ($document->facts->take(8) as $fact) {
            $lines[] = '• '.$fact->label.': '.$fact->value.($fact->verified ? '' : ' (unverified)');
        }
        $top = $document->parent_id ? ($document->parent ?? $document) : $document;
        if ($o = Opportunity::query()->where('fingerprint', sha1('document:'.$top->id))->first()) {
            $lines[] = 'Possible work: '.$o->title.' ('.mb_strtolower(Opportunity::STATUSES[$o->status] ?? $o->status).'). It isn’t a job until you say so: '.url('/opportunities/'.$o->id);
        }
        if ($po = $document->extraction['po'] ?? null) {
            // A PO's amounts are read in hundredths of its currency (pence, cents), whatever the currency: format()'s.
            $lines[] = 'PO '.($po['po_number'] ?? '').': '.count($po['lines']).' lines, '.Money::format($po['lines_total_minor'], $po['currency'] ?? 'GBP')
                .($po['lines_match_total'] === false ? ' — doesn’t match the stated total, check it' : '').'.';
        }
        $lines[] = url('/documents/'.$document->id);

        return implode("\n", $lines);
    }

    /** @return array{id:string, name:?string, mime:?string}|null */
    private static function fileOf(array $message): ?array
    {
        if (isset($message['document'])) {
            return ['id' => $message['document']['file_id'], 'name' => $message['document']['file_name'] ?? null, 'mime' => $message['document']['mime_type'] ?? null];
        }
        if (! empty($message['photo'])) {
            $largest = end($message['photo']);

            return ['id' => $largest['file_id'], 'name' => 'photo-'.now()->format('Ymd-His').'.jpg', 'mime' => 'image/jpeg'];
        }

        return null;
    }
}
