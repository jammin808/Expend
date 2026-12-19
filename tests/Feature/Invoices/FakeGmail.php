<?php

namespace Tests\Feature\Invoices;

use App\Domain\Gmail\GmailClient;
use App\Domain\Google\GmailQuota;
use App\Models\Setting;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use ZBateson\MailMimeParser\MailMimeParser;

/**
 * A pretend Gmail for the invoice email tests: conversations, drafts and sent mail kept in memory, answered through
 * Http::fake, so no test ever calls Google. It keeps every request (calls), can make the next drafts.create succeed in
 * Gmail and then time out, can stop answering (down) or answer every call with one status, and can do what you'd do in
 * Gmail yourself: edit a draft, delete it, or press Send.
 *
 * For the hourly check (Stage M) it also keeps Gmail's change log (history: every email received, drafted or sent adds
 * a record, and a draft saved again, deleted or sent deletes the message it held), answers profile, a general search
 * (newer_than, in:/-in:, after/before, from:(…), subject:(…), quoted phrases, OR groups, filename, has:attachment,
 * category), header-only reads (format metadata: only the metadataHeaders asked for, with the email's Content-Type, and
 * no parts), reads without bodies (format full with fields: nested parts, inline invitations), raw reads, labels and
 * batchModify, and can fail the next calls to a path with a status (failNext). It keeps the timeout each call was given
 * (timeouts) and can hang (hangs: each call waits out its timeout on the clock).
 *
 * As Gmail's own change log (users.history.list), it gives only each message's id and conversation, not its labels,
 * unless historyLabels is set.
 */
final class FakeGmail
{
    public const ACCOUNT = 'alex@example.test';

    /** @var array<string, array{id:string, threadId:string, labels:list<string>, at:int, headers:array<string,string>, text:string, files:array<string,string>, raw:?string}> */
    public array $messages = [];

    /** @var array<string, string> draft id => its message id */
    public array $drafts = [];

    /** @var list<string> "METHOD path?query" for each call */
    public array $calls = [];

    /** @var list<array> drafts.create bodies */
    public array $created = [];

    public bool $timeoutAfterCreate = false;

    public bool $down = false;

    public ?int $status = null;

    /** Gmail's change-log point now: each email added moves it on. */
    public int $historyId = 1000;

    /** @var list<array{id:string, messages:list<array{id:string, threadId:string, labelIds:list<string>}>, deleted?:list<array{id:string, threadId:string}>}> */
    public array $history = [];

    /** The change log gives each added message's labels too (Gmail "typically" gives only its id and conversation). */
    public bool $historyLabels = false;

    /** Asking for changes from before this answers 404 (Gmail no longer keeps them). */
    public ?int $historyFloor = null;

    /** Records per history page (Gmail's most is 100; small in tests to make pages). */
    public int $historyPageSize = 100;

    /** @var array<string, string> your own labels: id => name */
    public array $labels = [];

    /** @var list<array> batchModify bodies */
    public array $modified = [];

    /** Google ended the connection: the token endpoint answers invalid_grant. */
    public bool $revoked = false;

    /** Called with each request before it's answered (a test moves the clock, or adds a row, at that moment). */
    public ?\Closure $before = null;

    /** Gmail hangs: each call waits out its whole timeout (the clock moves on by it), then gets no answer. */
    public bool $hangs = false;

    /** @var list<?int> the timeout (seconds) each call was given, in order */
    public array $timeouts = [];

    /** @var list<array{status:int, prefix:?string, times:int, reason:?string}> */
    private array $failures = [];

    private int $n = 0;

    private const SYSTEM_LABELS = ['INBOX', 'SENT', 'DRAFT', 'SPAM', 'TRASH', 'CHAT', 'UNREAD', 'STARRED', 'IMPORTANT',
        'CATEGORY_PERSONAL', 'CATEGORY_PROMOTIONS', 'CATEGORY_SOCIAL', 'CATEGORY_UPDATES', 'CATEGORY_FORUMS'];

    /** $fakeHttp false: the caller answers HTTP itself and hands Gmail's requests to answer() (FakeCalendar does). */
    public static function install(bool $fakeHttp = true): self
    {
        Setting::put('gmail_refresh_token', 'rt');
        Setting::put('gmail_access_token', 'at');
        Setting::put('gmail_access_expires', now()->addDays(30)->timestamp);
        Setting::put('gmail_scopes', [GmailClient::SCOPE]);
        Setting::put('gmail_account', self::ACCOUNT);
        Setting::put('gmail_label_invoiced', false); // the ✓ Invoiced label has its own tests
        $gmail = new self;
        if ($fakeHttp) {
            Http::fake(fn (Request $request, array $options = []) => $gmail->answer($request, $options));
        }

        return $gmail;
    }

    /** An email you received, in a new conversation (or one given): its Gmail id, conversation and Message-ID. */
    public function receive(string $from, string $subject, ?string $thread = null, array $headers = [], ?int $at = null): array
    {
        $id = 'g'.(++$this->n);
        $thread ??= 't'.$this->n;
        $messageId = 'msg'.$this->n.'@'.rtrim(substr(strrchr($from, '@') ?: '@mail.example.test', 1), '>');
        $this->messages[$id] = ['id' => $id, 'threadId' => $thread, 'labels' => ['INBOX'], 'at' => $at ?? now()->subDays(10)->timestamp,
            'headers' => ['From' => $from, 'To' => self::ACCOUNT, 'Subject' => $subject, 'Message-ID' => '<'.$messageId.'>'] + $headers, 'text' => 'Hello', 'files' => [], 'raw' => null];
        $this->added($id);

        return ['id' => $id, 'thread' => $thread, 'message_id' => $messageId];
    }

    /**
     * An email arriving, as the hourly check sees it. $o: thread, labels (INBOX unless given), files (name => content),
     * calendar (an invitation sent inline: its .ics text), headers, text, at (seconds).
     *
     * @return array{id:string, thread:string, message_id:string}
     */
    public function arrive(string $from, string $subject, array $o = []): array
    {
        $id = 'g'.(++$this->n);
        $thread = $o['thread'] ?? 't'.$this->n;
        $messageId = 'msg'.$this->n.'@'.rtrim(substr(strrchr($from, '@') ?: '@mail.example.test', 1), '>');
        $this->messages[$id] = ['id' => $id, 'threadId' => $thread, 'labels' => $o['labels'] ?? ['INBOX'], 'at' => $o['at'] ?? now()->subMinutes(5)->timestamp,
            'headers' => ['From' => $from, 'To' => self::ACCOUNT, 'Subject' => $subject, 'Message-ID' => '<'.$messageId.'>'] + ($o['headers'] ?? []),
            'text' => $o['text'] ?? 'Hello', 'files' => $o['files'] ?? [],
            'inline' => isset($o['calendar']) ? [['mime' => 'text/calendar', 'data' => $o['calendar']]] : [], 'raw' => null];
        $this->added($id);

        return ['id' => $id, 'thread' => $thread, 'message_id' => $messageId];
    }

    /**
     * Fail the next $times calls whose path starts $prefix (any path when null) with $status (429: rate limited), and
     * Google's reason ($reason, e.g. dailyLimitExceeded with a 403; else the usual one for the status).
     */
    public function failNext(int $status, ?string $pathPrefix = null, int $times = 1, ?string $reason = null): self
    {
        $this->failures[] = ['status' => $status, 'prefix' => $pathPrefix, 'times' => $times, 'reason' => $reason];

        return $this;
    }

    /** @return list<string> the calls made to one path (no query), e.g. "GET messages/g3" */
    public function callsTo(string $prefix): array
    {
        return array_values(array_filter($this->calls, fn ($c) => str_starts_with((string) preg_replace('/^[A-Z]+ /', '', $c), $prefix)));
    }

    /** A message was added to the mailbox: Gmail's change log moves on. */
    private function added(string $id): void
    {
        $m = $this->messages[$id];
        $this->history[] = ['id' => (string) (++$this->historyId), 'messages' => [['id' => $id, 'threadId' => $m['threadId'], 'labelIds' => $m['labels']]]];
    }

    /** A message was deleted for good (a draft saved again, deleted or sent): Gmail's change log says so. */
    private function deleted(array $m): void
    {
        $this->history[] = ['id' => (string) (++$this->historyId), 'messages' => [], 'deleted' => [['id' => $m['id'], 'threadId' => $m['threadId']]]];
    }

    /** The message a draft holds now. */
    public function draft(string $draftId): ?array
    {
        return isset($this->drafts[$draftId]) ? $this->messages[$this->drafts[$draftId]] : null;
    }

    /** You edit the draft in Gmail: it gets a new message id (the change log adds the new one and deletes the old). */
    public function edit(string $draftId, array $headers = [], ?string $text = null): string
    {
        $old = $this->messages[$this->drafts[$draftId]];
        unset($this->messages[$old['id']]);
        $id = 'g'.(++$this->n);
        $this->messages[$id] = ['id' => $id, 'headers' => $headers + $old['headers'], 'text' => $text ?? $old['text']] + $old;
        $this->drafts[$draftId] = $id;
        $this->added($id);
        $this->deleted($old);

        return $id;
    }

    /**
     * You write a reply in Gmail and it saves the draft $saves times as you type: each save is a new message (the change
     * log adds it and deletes the one before). Returns the draft's id.
     */
    public function writeDraft(string $thread, string $subject, int $saves = 3): string
    {
        $draftId = 'r-typed-'.(++$this->n);
        $first = $this->arrive('Alex Smith <'.self::ACCOUNT.'>', $subject, ['thread' => $thread, 'labels' => ['DRAFT']]);
        $this->drafts[$draftId] = $first['id'];
        for ($i = 1; $i < $saves; $i++) {
            $this->edit($draftId, [], 'Typing '.$i);
        }

        return $draftId;
    }

    /** What the calls so far cost in Gmail's quota units (GmailQuota::cost). */
    public function units(): int
    {
        $units = 0;
        foreach ($this->calls as $call) {
            [$method, $rest] = explode(' ', $call, 2);
            if (str_starts_with($rest, 'https://')) {
                continue; // not Gmail (Google's sign-in, Telegram)
            }
            $units += GmailQuota::cost($method, 'https://gmail.googleapis.com/gmail/v1/users/me/'.$rest, (string) parse_url('x://y/'.$rest, PHP_URL_QUERY));
        }

        return $units;
    }

    /** You delete the draft in Gmail. */
    public function deleteByHand(string $draftId): void
    {
        $old = $this->messages[$this->drafts[$draftId]];
        unset($this->messages[$this->drafts[$draftId]], $this->drafts[$draftId]);
        $this->deleted($old);
    }

    /** You press Send in Gmail: the draft goes, a sent message (with Gmail's own Message-ID) takes its place. */
    public function sendByHand(string $draftId, bool $keepPdf = true): array
    {
        return $this->sendDraft($draftId, $keepPdf);
    }

    /** @return list<array> the messages sent */
    public function sent(): array
    {
        return array_values(array_filter($this->messages, fn ($m) => in_array('SENT', $m['labels'], true)));
    }

    public function answer(Request $request, array $options = []): mixed
    {
        $this->timeouts[] = isset($options['timeout']) ? (int) $options['timeout'] : null;
        $url = $request->url();
        $path = (string) preg_replace('#^https://gmail\.googleapis\.com/gmail/v1/users/me/#', '', (string) strtok($url, '?'));
        $query = [];
        foreach (explode('&', (string) parse_url($url, PHP_URL_QUERY)) as $pair) {
            if ($pair !== '') {
                [$k, $v] = array_pad(explode('=', $pair, 2), 2, '');
                $query[urldecode($k)][] = urldecode($v);
            }
        }
        $this->calls[] = $request->method().' '.$path.(parse_url($url, PHP_URL_QUERY) ? '?'.parse_url($url, PHP_URL_QUERY) : '');
        if ($this->before) {
            ($this->before)($request, $path);
        }
        if ($this->hangs) {
            Carbon::setTestNow(Carbon::now()->addSeconds($this->timeouts[array_key_last($this->timeouts)] ?? 30));

            return Http::failedConnection();
        }
        if (str_starts_with($url, 'https://oauth2.googleapis.com/token') && ! $this->down) {
            return $this->revoked
                ? Http::response(['error' => 'invalid_grant', 'error_description' => 'Token has been expired or revoked.'], 400)
                : Http::response(['access_token' => 'at2', 'expires_in' => 3600]);
        }
        if ($this->down) {
            return Http::failedConnection();
        }
        foreach ($this->failures as $i => $failure) {
            if ($failure['times'] > 0 && ($failure['prefix'] === null || str_starts_with($path, $failure['prefix']))) {
                $this->failures[$i]['times']--;

                return self::error($failure['status'], $failure['reason']);
            }
        }
        if ($this->status !== null) {
            return Http::response(['error' => ['message' => 'HTTP '.$this->status]], $this->status);
        }
        $format = $query['format'][0] ?? 'full';
        $method = $request->method();
        $bodies = ! isset($query['fields']); // a fields mask without body: headers and parts only

        if ($method === 'POST' && $path === 'drafts') {
            return $this->create($request->data());
        }
        if ($method === 'POST' && $path === 'drafts/send') {
            $draftId = (string) ($request->data()['id'] ?? '');
            if (! isset($this->drafts[$draftId])) {
                return self::notFound();
            }
            $sent = $this->sendDraft($draftId, true);

            return Http::response(['id' => $sent['id'], 'threadId' => $sent['threadId'], 'labelIds' => $sent['labels']]);
        }
        if ($method === 'DELETE' && preg_match('#^drafts/([^/]+)$#', $path, $m)) {
            if (! isset($this->drafts[$m[1]])) {
                return self::notFound();
            }
            $this->deleteByHand($m[1]);

            return Http::response('', 204);
        }
        if ($method === 'GET' && $path === 'drafts') {
            $words = preg_match('/^subject:\((.*)\)$/', $query['q'][0] ?? '', $m) ? array_filter(explode(' ', mb_strtolower($m[1]))) : [];
            $list = [];
            foreach ($this->drafts as $id => $messageId) {
                $subject = mb_strtolower($this->messages[$messageId]['headers']['Subject'] ?? '');
                if (collect($words)->every(fn ($w) => str_contains($subject, $w))) {
                    $list[] = ['id' => $id, 'message' => ['id' => $messageId, 'threadId' => $this->messages[$messageId]['threadId']]];
                }
            }

            return Http::response($list === [] ? ['resultSizeEstimate' => 0] : ['drafts' => $list]);
        }
        if ($method === 'GET' && preg_match('#^drafts/([^/]+)$#', $path, $m)) {
            return isset($this->drafts[$m[1]]) ? Http::response(['id' => $m[1], 'message' => $this->api($this->messages[$this->drafts[$m[1]]], $format)]) : self::notFound();
        }
        if ($method === 'GET' && preg_match('#^threads/([^/]+)$#', $path, $m)) {
            $messages = array_values(array_filter($this->messages, fn ($msg) => $msg['threadId'] === $m[1]));

            return $messages === [] ? self::notFound() : Http::response(['id' => $m[1], 'messages' => array_map(fn ($msg) => $this->api($msg, $format), $messages)]);
        }
        if ($method === 'GET' && $path === 'messages') {
            // Two searches are faked: the Message-ID one (rfc822msgid:<id>), and sent mail with a file since a time
            // (in:sent filename:"INV-0001.pdf" after:<seconds>).
            $q = $query['q'][0] ?? '';
            if (preg_match('/^in:sent filename:"([^"]+)" after:(\d+)$/', $q, $m)) {
                $found = array_values(array_filter($this->messages, fn ($msg) => in_array('SENT', $msg['labels'], true) && isset($msg['files'][$m[1]]) && $msg['at'] >= (int) $m[2]));

                return Http::response(['messages' => array_map(fn ($msg) => ['id' => $msg['id'], 'threadId' => $msg['threadId']], $found)]);
            }
            if (preg_match('/^rfc822msgid:(.+)$/', $q, $m)) {
                $wanted = '<'.trim($m[1], '<>').'>';
                $found = array_values(array_filter($this->messages, fn ($msg) => ($msg['headers']['Message-ID'] ?? null) === $wanted));

                return Http::response(['messages' => array_map(fn ($msg) => ['id' => $msg['id'], 'threadId' => $msg['threadId']], $found)]);
            }
            // Any other search: newest first, a page at a time (only those carrying labelIds, when given).
            $found = $this->search($q);
            if (isset($query['labelIds'][0])) {
                $found = array_values(array_filter($found, fn ($msg) => in_array($query['labelIds'][0], $msg['labels'], true)));
            }
            usort($found, fn ($a, $b) => [$b['at'], (int) substr($b['id'], 1)] <=> [$a['at'], (int) substr($a['id'], 1)]);
            $offset = (int) ($query['pageToken'][0] ?? 0);
            $size = max(1, (int) ($query['maxResults'][0] ?? 100));
            $page = array_slice($found, $offset, $size);
            $body = $page === [] ? ['resultSizeEstimate' => 0] : ['messages' => array_map(fn ($msg) => ['id' => $msg['id'], 'threadId' => $msg['threadId']], $page), 'resultSizeEstimate' => count($found)];
            if ($offset + $size < count($found)) {
                $body['nextPageToken'] = (string) ($offset + $size);
            }

            return Http::response($body);
        }
        if ($method === 'GET' && preg_match('#^messages/([^/]+)$#', $path, $m)) {
            if (! isset($this->messages[$m[1]])) {
                return self::notFound();
            }
            if ($format === 'raw') {
                $msg = $this->messages[$m[1]];

                return Http::response(['id' => $msg['id'], 'threadId' => $msg['threadId'], 'labelIds' => $msg['labels'], 'internalDate' => (string) ($msg['at'] * 1000),
                    'raw' => rtrim(strtr(base64_encode($msg['raw'] ?? $this->mime($msg)), '+/', '-_'), '=')]);
            }

            return Http::response($this->api($this->messages[$m[1]], $format, $bodies, $query['metadataHeaders'] ?? null));
        }
        if ($method === 'GET' && $path === 'profile') {
            return Http::response(['emailAddress' => self::ACCOUNT, 'messagesTotal' => count($this->messages), 'historyId' => (string) $this->historyId]);
        }
        if ($method === 'GET' && $path === 'history') {
            $start = (int) ($query['startHistoryId'][0] ?? 0);
            if ($this->historyFloor !== null && $start < $this->historyFloor) {
                return self::notFound();
            }
            $records = array_values(array_filter($this->history, fn ($r) => (int) $r['id'] > $start));
            $offset = (int) ($query['pageToken'][0] ?? 0);
            $size = max(1, min((int) ($query['maxResults'][0] ?? 100), $this->historyPageSize));
            $page = array_slice($records, $offset, $size);
            $body = ['historyId' => (string) $this->historyId];
            if ($page !== []) {
                // Gmail gives only the kinds of change asked for (historyTypes), and for each message typically only its id
                // and conversation.
                $types = $query['historyTypes'] ?? ['messageAdded', 'messageDeleted', 'labelAdded', 'labelRemoved'];
                $body['history'] = array_map(fn ($r) => ['id' => $r['id'],
                    'messages' => array_map(fn ($x) => ['id' => $x['id'], 'threadId' => $x['threadId']], [...$r['messages'], ...($r['deleted'] ?? [])])]
                    + (in_array('messageAdded', $types, true) && $r['messages'] !== []
                        ? ['messagesAdded' => array_map(fn ($x) => ['message' => $this->historyLabels ? $x : ['id' => $x['id'], 'threadId' => $x['threadId']]], $r['messages'])] : [])
                    + (in_array('messageDeleted', $types, true) && ($r['deleted'] ?? []) !== []
                        ? ['messagesDeleted' => array_map(fn ($x) => ['message' => $x], $r['deleted'])] : []), $page);
            }
            if ($offset + $size < count($records)) {
                $body['nextPageToken'] = (string) ($offset + $size);
            }

            return Http::response($body);
        }
        if ($method === 'GET' && $path === 'labels') {
            $list = array_map(fn ($l) => ['id' => $l, 'name' => $l, 'type' => 'system'], self::SYSTEM_LABELS);
            foreach ($this->labels as $id => $name) {
                $list[] = ['id' => $id, 'name' => $name, 'type' => 'user'];
            }

            return Http::response(['labels' => $list]);
        }
        if ($method === 'POST' && $path === 'labels') {
            $name = (string) ($request->data()['name'] ?? '');
            if ($name === '' || in_array(mb_strtolower($name), array_map('mb_strtolower', [...$this->labels, ...self::SYSTEM_LABELS]), true)) {
                return Http::response(['error' => ['code' => 409, 'message' => 'Label name exists or conflicts', 'status' => 'ALREADY_EXISTS']], 409);
            }
            $id = 'Label_'.(++$this->n);
            $this->labels[$id] = $name;

            return Http::response(['id' => $id, 'name' => $name, 'type' => 'user'] + $request->data());
        }
        if ($method === 'POST' && $path === 'messages/batchModify') {
            $body = $request->data();
            $this->modified[] = $body;
            $add = (array) ($body['addLabelIds'] ?? []);
            $remove = (array) ($body['removeLabelIds'] ?? []);
            foreach ([...$add, ...$remove] as $label) {
                if (! in_array($label, self::SYSTEM_LABELS, true) && ! isset($this->labels[$label])) {
                    return Http::response(['error' => ['code' => 400, 'message' => 'Invalid label: '.$label]], 400);
                }
            }
            foreach ((array) ($body['ids'] ?? []) as $id) {
                if (! isset($this->messages[$id])) {
                    return Http::response(['error' => ['code' => 400, 'message' => 'Invalid id value']], 400);
                }
            }
            foreach ((array) ($body['ids'] ?? []) as $id) {
                $labels = array_values(array_diff(array_unique([...$this->messages[$id]['labels'], ...$add]), $remove));
                $this->messages[$id]['labels'] = $labels;
            }

            return Http::response('', 204);
        }

        return Http::response(['error' => ['message' => 'Not faked: '.$method.' '.$path]], 400);
    }

    private function create(array $body): mixed
    {
        $this->created[] = $body;
        $raw = (string) base64_decode(strtr((string) ($body['message']['raw'] ?? ''), '-_', '+/'));
        $parsed = (new MailMimeParser)->parse($raw, false);
        $headers = [];
        foreach ($parsed->getAllHeaders() as $h) {
            // Gmail gives header values decoded (a Subject in =?utf-8?…?= words reads as typed), unfolded.
            $headers[$h->getName()] ??= $h->getName() === 'Subject' ? (string) $h->getValue() : (string) preg_replace('/\r?\n[ \t]+/', ' ', $h->getRawValue());
        }
        $files = [];
        foreach ($parsed->getAllAttachmentParts() as $part) {
            $files[(string) $part->getFilename()] = (string) $part->getContent();
        }
        $id = 'g'.(++$this->n);
        $thread = $body['message']['threadId'] ?? 't'.$this->n;
        $this->messages[$id] = ['id' => $id, 'threadId' => $thread, 'labels' => ['DRAFT'], 'at' => now()->timestamp, 'headers' => $headers,
            'text' => str_replace("\r\n", "\n", (string) $parsed->getTextContent()), 'files' => $files, 'raw' => $raw];
        $draftId = 'r'.$this->n;
        $this->drafts[$draftId] = $id;
        $this->added($id);
        if ($this->timeoutAfterCreate) {
            $this->timeoutAfterCreate = false;

            return Http::failedConnection('Operation timed out after 10001 milliseconds');
        }

        return Http::response(['id' => $draftId, 'message' => ['id' => $id, 'threadId' => $thread, 'labelIds' => ['DRAFT']]]);
    }

    private function sendDraft(string $draftId, bool $keepPdf): array
    {
        $draft = $this->messages[$this->drafts[$draftId]];
        unset($this->messages[$draft['id']], $this->drafts[$draftId]);
        $id = 'g'.(++$this->n);
        $this->messages[$id] = ['id' => $id, 'labels' => ['SENT'], 'at' => now()->timestamp, 'files' => $keepPdf ? $draft['files'] : [],
            'headers' => ['Message-ID' => '<CAgmail'.$this->n.'@mail.gmail.com>'] + $draft['headers']] + $draft;
        $this->added($id);
        $this->deleted($draft);

        return $this->messages[$id];
    }

    /**
     * A message as the API gives it. format metadata: its headers only (those in $only when asked), with its
     * Content-Type (one part, or multipart/mixed with files or an invitation), and no parts.
     *
     * @param  ?list<string>  $only
     */
    private function api(array $m, string $format, bool $bodies = true, ?array $only = null): array
    {
        $headers = $m['headers'];
        if ($format === 'metadata') {
            $headers += ['Content-Type' => ($m['files'] !== [] || ($m['inline'] ?? []) !== []) ? 'multipart/mixed; boundary="b'.md5($m['id']).'"' : 'text/plain; charset="UTF-8"'];
            if ($only !== null) {
                $wanted = array_map('mb_strtolower', $only);
                $headers = array_filter($headers, fn ($v, $k) => in_array(mb_strtolower((string) $k), $wanted, true), ARRAY_FILTER_USE_BOTH);
            }
        }
        $payload = ['headers' => collect($headers)->map(fn ($v, $k) => ['name' => $k, 'value' => $v])->values()->all()];
        if ($format === 'metadata') {
            $payload['mimeType'] = (string) strtok((string) ($m['headers']['Content-Type'] ?? $headers['Content-Type'] ?? 'text/plain'), ';');
        }
        if ($format === 'full') {
            $text = ['mimeType' => 'text/plain', 'filename' => '', 'body' => ['data' => self::b64($m['text'])]];
            $parts = [$text];
            if (($m['inline'] ?? []) !== []) {
                $alternative = [$text];
                foreach ($m['inline'] as $inline) {
                    $alternative[] = ['mimeType' => $inline['mime'], 'filename' => '', 'body' => ['data' => self::b64($inline['data'])]];
                }
                $parts = [['mimeType' => 'multipart/alternative', 'filename' => '', 'parts' => $alternative]];
            }
            foreach ($m['files'] as $name => $data) {
                $parts[] = ['mimeType' => self::mimeOf((string) $name), 'filename' => (string) $name, 'body' => ['attachmentId' => 'a'.md5((string) $name), 'size' => strlen($data)]];
            }
            $payload['mimeType'] = 'multipart/mixed';
            $payload['filename'] = '';
            $payload['parts'] = $bodies ? $parts : self::withoutBodies($parts);
        }

        return ['id' => $m['id'], 'threadId' => $m['threadId'], 'labelIds' => $m['labels'], 'internalDate' => (string) ($m['at'] * 1000), 'payload' => $payload];
    }

    /** @param  list<array>  $parts */
    private static function withoutBodies(array $parts): array
    {
        return array_map(function (array $part) {
            unset($part['body']);
            if (isset($part['parts'])) {
                $part['parts'] = self::withoutBodies($part['parts']);
            }

            return $part;
        }, $parts);
    }

    /** The email as Gmail's raw format holds it: headers, the text, an inline invitation, attachments. */
    private function mime(array $m): string
    {
        $boundary = 'b'.md5($m['id']);
        $head = '';
        foreach ($m['headers'] + ['Date' => date('r', $m['at']), 'MIME-Version' => '1.0'] as $name => $value) {
            $head .= $name.': '.$value."\r\n";
        }
        $body = "--{$boundary}\r\nContent-Type: text/plain; charset=utf-8\r\n\r\n".$m['text']."\r\n";
        foreach ($m['inline'] ?? [] as $inline) {
            $body .= "--{$boundary}\r\nContent-Type: {$inline['mime']}; charset=utf-8; method=REQUEST\r\n\r\n".$inline['data']."\r\n";
        }
        foreach ($m['files'] as $name => $data) {
            $body .= "--{$boundary}\r\nContent-Type: ".self::mimeOf((string) $name)."; name=\"{$name}\"\r\nContent-Disposition: attachment; filename=\"{$name}\"\r\n"
                ."Content-Transfer-Encoding: base64\r\n\r\n".chunk_split(base64_encode($data), 76, "\r\n");
        }

        return $head."Content-Type: multipart/mixed; boundary=\"{$boundary}\"\r\n\r\n".$body."--{$boundary}--\r\n";
    }

    private static function mimeOf(string $name): string
    {
        return match (strtolower(pathinfo($name, PATHINFO_EXTENSION))) {
            'pdf' => 'application/pdf',
            'ics' => 'application/ics',
            'doc' => 'application/msword',
            'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'png' => 'image/png',
            'jpg', 'jpeg' => 'image/jpeg',
            'txt' => 'text/plain',
            default => 'application/octet-stream',
        };
    }

    private static function b64(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    /** @return list<array> the messages a Gmail search finds (a small subset of Gmail's syntax; see the class note) */
    private function search(string $q): array
    {
        preg_match_all('/\(|\)|"[^"]*"|-(?=\S)|[^\s()"]+/', $q, $m);
        $tokens = $m[0];
        $pos = 0;
        $expr = self::parseAnd($tokens, $pos);

        return array_values(array_filter($this->messages, fn ($msg) => $this->matches($expr, $msg, null)));
    }

    private static function parseAnd(array $tokens, int &$pos): array
    {
        $items = [];
        while ($pos < count($tokens) && $tokens[$pos] !== ')') {
            $items[] = self::parseOr($tokens, $pos);
        }

        return ['and', $items];
    }

    private static function parseOr(array $tokens, int &$pos): array
    {
        $node = self::parseUnary($tokens, $pos);
        while (($tokens[$pos] ?? null) === 'OR') {
            $pos++;
            $node = ['or', [$node, self::parseUnary($tokens, $pos)]];
        }

        return $node;
    }

    private static function parseUnary(array $tokens, int &$pos): array
    {
        if (($tokens[$pos] ?? null) === '-') {
            $pos++;

            return ['not', self::parseUnary($tokens, $pos)];
        }
        $token = $tokens[$pos++] ?? '';
        if ($token === '(') {
            $node = self::parseAnd($tokens, $pos);
            $pos++; // )

            return $node;
        }
        if (str_starts_with($token, '"')) {
            return ['word', trim($token, '"')];
        }
        if (preg_match('/^([a-z_0-9]+):(.*)$/i', $token, $f)) {
            if ($f[2] !== '') {
                return ['field', strtolower($f[1]), ['word', $f[2]]];
            }
            $next = $tokens[$pos] ?? '';
            if ($next === '(') {
                $pos++;
                $value = self::parseAnd($tokens, $pos);
                $pos++;

                return ['field', strtolower($f[1]), $value];
            }
            $pos++;

            return ['field', strtolower($f[1]), ['word', trim($next, '"')]];
        }

        return ['word', $token];
    }

    private function matches(array $node, array $msg, ?string $field): bool
    {
        return match ($node[0]) {
            'and' => collect($node[1])->every(fn ($n) => $this->matches($n, $msg, $field)),
            'or' => collect($node[1])->contains(fn ($n) => $this->matches($n, $msg, $field)),
            'not' => ! $this->matches($node[1], $msg, $field),
            'field' => $this->matches($node[2], $msg, $node[1]),
            default => $this->leaf((string) $node[1], $msg, $field),
        };
    }

    private function leaf(string $value, array $msg, ?string $field): bool
    {
        $v = mb_strtolower($value);
        $word = fn (string $text) => preg_match('/(?<![\p{L}\p{N}])'.preg_quote($v, '/').'(?![\p{L}\p{N}])/iu', $text) === 1;
        $labels = ['inbox' => 'INBOX', 'sent' => 'SENT', 'drafts' => 'DRAFT', 'draft' => 'DRAFT', 'chats' => 'CHAT', 'chat' => 'CHAT', 'spam' => 'SPAM', 'trash' => 'TRASH'];
        $date = fn (string $d) => ctype_digit($d) ? (int) $d : (int) strtotime(str_replace('/', '-', $d));

        return match ($field) {
            'in' => $v === 'anywhere' || in_array($labels[$v] ?? strtoupper($v), $msg['labels'], true),
            'category' => in_array('CATEGORY_'.strtoupper($v), $msg['labels'], true),
            'label' => in_array($value, $msg['labels'], true) || in_array($value, array_map(fn ($l) => $this->labels[$l] ?? $l, $msg['labels']), true),
            'newer_than', 'older_than' => preg_match('/^(\d+)([dmy])$/', $v, $p) === 1
                && (($msg['at'] >= now()->sub(['d' => 'days', 'm' => 'months', 'y' => 'years'][$p[2]], (int) $p[1])->timestamp) === ($field === 'newer_than')),
            'after' => $msg['at'] >= $date($v),
            'before' => $msg['at'] < $date($v),
            'from' => $v === 'me' ? str_contains(mb_strtolower($msg['headers']['From'] ?? ''), self::ACCOUNT) : str_contains(mb_strtolower($msg['headers']['From'] ?? ''), $v),
            'to' => str_contains(mb_strtolower(($msg['headers']['To'] ?? '').' '.($msg['headers']['Cc'] ?? '')), $v),
            'subject' => $word($msg['headers']['Subject'] ?? ''),
            'filename' => collect(array_keys($msg['files']))->contains(fn ($n) => str_contains(mb_strtolower((string) $n), $v)),
            'has' => $v === 'attachment' ? $msg['files'] !== [] : false,
            null => $word(implode("\n", [$msg['headers']['Subject'] ?? '', $msg['headers']['From'] ?? '', $msg['text'], ...array_map('strval', array_keys($msg['files']))])),
            default => false,
        };
    }

    /** A Google error with its status: 429 is rate limited (as Gmail says it), 403 a refusal (or $reason's). */
    private static function error(int $status, ?string $reason = null): mixed
    {
        $reason ??= match ($status) {
            429 => 'rateLimitExceeded',
            403 => 'insufficientPermissions',
            404 => 'notFound',
            default => 'backendError',
        };
        $message = match (true) {
            $reason === 'dailyLimitExceeded' => 'Daily Limit Exceeded',
            $reason === 'userRateLimitExceeded' => 'User Rate Limit Exceeded',
            $status === 403 => 'Request had insufficient authentication scopes.',
            default => 'HTTP '.$status,
        };

        return Http::response(['error' => ['code' => $status, 'message' => $message, 'errors' => [['reason' => $reason]]]], $status);
    }

    private static function notFound(): mixed
    {
        return Http::response(['error' => ['code' => 404, 'message' => 'Requested entity was not found.']], 404);
    }
}
