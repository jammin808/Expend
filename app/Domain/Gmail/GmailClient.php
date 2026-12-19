<?php

namespace App\Domain\Gmail;

use App\Domain\Audit\AuditLog;
use App\Domain\Google\GoogleAuth;
use App\Models\Setting;
use Illuminate\Support\Facades\Http;

/**
 * Gmail access through Google's own API and your own Google sign-in client.
 *
 * The gmail.modify scope is requested: read, change labels and work with drafts. Google's permission is broad (it
 * can't delete mail permanently, but it could change mail), so the app's code only ever reads, adds or removes its own
 * "✓ Invoiced" label (GmailLabeller), and puts an issued invoice or a reminder you asked for in your drafts
 * (GmailDrafts). It sends one of those drafts only when you press Send, and deletes only its own drafts you haven't
 * edited; it never moves or deletes your mail. Connections made with read-only access keep working for reading. The
 * refresh token is stored encrypted; disconnecting revokes it at Google.
 *
 * The sign-in, the tokens and every call go through Google\GoogleAuth. A request Gmail refuses throws a GoogleError (a
 * RuntimeException) whose code is the HTTP status (404: it isn't there any more), so callers can tell a draft you
 * deleted from Gmail being unreachable.
 */
final class GmailClient
{
    public const SCOPE = 'https://www.googleapis.com/auth/gmail.modify';

    public const READONLY = 'https://www.googleapis.com/auth/gmail.readonly';

    private const API = 'https://gmail.googleapis.com/gmail/v1/users/me/';

    /**
     * What meta() with parts asks Gmail for: the message's ids, labels, date, headers and its parts' types and file
     * names, three levels down. No body (text or attachment) is in the answer, but Gmail counts it as a whole email
     * (format full: 60 quota units).
     */
    public const META_FIELDS = 'id,threadId,labelIds,internalDate,payload(mimeType,filename,headers,parts(mimeType,filename,parts(mimeType,filename,parts(mimeType,filename))))';

    /** The headers meta() reads (format metadata: 20 quota units, no parts). */
    public const META_HEADERS = ['From', 'Subject', 'Message-ID', 'In-Reply-To', 'References', 'List-Unsubscribe', 'Content-Type', 'Content-Class'];

    /** What meta() without parts asks Gmail for. */
    public const HEADER_FIELDS = 'id,threadId,labelIds,internalDate,payload(mimeType,headers)';

    /** A part that is a calendar invitation, whatever its file name. */
    public const CALENDAR_TYPES = ['text/calendar', 'application/ics'];

    public static function configured(): bool
    {
        return Setting::get('google_client_id') && Setting::get('google_client_secret');
    }

    public static function connected(): bool
    {
        return Setting::get('gmail_refresh_token') !== null;
    }

    /**
     * Whether Google let Expend read your Gmail at all. Since Stage C a sign-in can allow only the calendar (Gmail's box
     * left unticked): connected, but no Gmail permission.
     */
    public static function canRead(): bool
    {
        return self::connected() && array_intersect([self::SCOPE, self::READONLY], (array) Setting::get('gmail_scopes')) !== [];
    }

    /** Whether the connection allows adding labels (connections made before labels were added are read-only). */
    public static function canModify(): bool
    {
        return self::connected() && in_array(self::SCOPE, (array) Setting::get('gmail_scopes'), true);
    }

    public static function redirectUri(): string
    {
        return url('/settings/gmail/callback');
    }

    /** The Google account Expend reads now, in small letters (null when it isn't known). */
    public static function account(): ?string
    {
        $account = mb_strtolower(trim((string) Setting::get('gmail_account')));

        return str_contains($account, '@') ? $account : null;
    }

    /**
     * Gmail on the web, in the account Expend reads (/mail/u/<address>/, which Gmail opens as that account whichever
     * one the browser signed in first): a conversation, or the drafts.
     */
    public static function webLink(?string $thread = null): string
    {
        $account = self::account();
        $user = $account !== null ? str_replace('%40', '@', rawurlencode($account)) : '0';

        return 'https://mail.google.com/mail/u/'.$user.'/'.($thread !== null && $thread !== '' ? '#all/'.rawurlencode($thread) : '#drafts');
    }

    /**
     * A Gmail link for Telegram (a button, or the words of a message sent again without its buttons): the chat never
     * holds an email address, so the account's address in each Gmail link gives way to the first account (a phone opens
     * Gmail's app, which keeps its own account).
     */
    public static function chatLink(string $url): string
    {
        return (string) preg_replace('~(https://mail\.google\.com/mail/u/)[^/#?\s]*@[^/#?\s]*/~i', '${1}0/', $url);
    }

    /** The Google consent URL (Google\GoogleAuth::authUrl). */
    public static function authUrl(): string
    {
        return GoogleAuth::authUrl();
    }

    public static function disconnect(): void
    {
        if ($token = Setting::get('gmail_refresh_token')) {
            try {
                Http::asForm()->timeout(10)->post('https://oauth2.googleapis.com/revoke', ['token' => $token]);
            } catch (\Throwable $e) {
                report($e); // the tokens are still removed below; access can also be removed at myaccount.google.com
            }
        }
        // The account is remembered apart (gmail_last_account), so connecting a different one later still resets what
        // Expend kept about this one's mail (GoogleAccountChanged).
        if ($account = Setting::get('gmail_account')) {
            Setting::put('gmail_last_account', $account);
        }
        foreach (['gmail_refresh_token', 'gmail_access_token', 'gmail_access_expires', 'gmail_account', 'gmail_scopes', 'google_scopes'] as $key) {
            Setting::put($key, null);
        }
        AuditLog::record('settings.gmail_disconnected', 'Settings');
    }

    /**
     * GET a Gmail API path, for example "messages" or "messages/{id}". The query may be a string, for a parameter Gmail
     * takes more than once (metadataHeaders=To&metadataHeaders=Subject). With a timeout (seconds), a request made while
     * you wait, it isn't retried after a wait (Google\GoogleAuth::request).
     */
    public static function get(string $path, array|string $query = [], ?int $timeout = null): array
    {
        return GoogleAuth::request('GET', self::API.$path, $query, null, [], $timeout)->json() ?? [];
    }

    /** POST to a Gmail API path, for example "labels", "messages/batchModify", "drafts" or "drafts/send". */
    public static function post(string $path, array $body, ?int $timeout = null): array
    {
        return GoogleAuth::request('POST', self::API.$path, [], $body, [], $timeout)->json() ?? [];
    }

    /** DELETE a Gmail API path: only ever one of Expend's own drafts ("drafts/{id}"). */
    public static function delete(string $path, ?int $timeout = null): void
    {
        GoogleAuth::request('DELETE', self::API.$path, [], null, [], $timeout);
    }

    /** @return array{ids:list<string>, next:?string} */
    public static function search(string $query, ?string $pageToken = null, int $max = 100): array
    {
        $data = self::get('messages', array_filter(['q' => $query, 'maxResults' => $max, 'pageToken' => $pageToken]));

        return ['ids' => array_column($data['messages'] ?? [], 'id'), 'next' => $data['nextPageToken'] ?? null];
    }

    /** @return array{raw:string, thread_id:?string, sent_at:?int, label_ids:list<string>} */
    public static function message(string $id): array
    {
        $data = self::get('messages/'.rawurlencode($id), ['format' => 'raw']);

        return [
            'raw' => (string) base64_decode(strtr((string) ($data['raw'] ?? ''), '-_', '+/')),
            'thread_id' => $data['threadId'] ?? null,
            'sent_at' => isset($data['internalDate']) ? intdiv((int) $data['internalDate'], 1000) : null,
            'label_ids' => array_values(array_map('strval', (array) ($data['labelIds'] ?? []))),
        ];
    }

    /**
     * Gmail's change log from a point (startHistoryId): the messages added since, and those deleted for good (Gmail
     * deletes a draft each time it's saved again), a page of 100 records, oldest first. Gmail usually gives only a
     * message's id and conversation here, not its labels (users.history.list). A point too old for Gmail to keep
     * answers 404 (GoogleError code 404).
     *
     * @return array{records: list<array{id:string, messages: list<array{id:string, threadId:?string, labelIds:list<string>}>, deleted: list<string>}>, next:?string, historyId:string}
     */
    public static function history(string $start, ?string $pageToken = null): array
    {
        $query = http_build_query(array_filter(['startHistoryId' => $start, 'maxResults' => 100, 'pageToken' => $pageToken], fn ($v) => $v !== null))
            .'&historyTypes=messageAdded&historyTypes=messageDeleted';
        $data = self::get('history', $query);
        $records = [];
        foreach ((array) ($data['history'] ?? []) as $record) {
            $messages = [];
            foreach ((array) ($record['messagesAdded'] ?? []) as $added) {
                $message = (array) ($added['message'] ?? []);
                if (isset($message['id'])) {
                    $messages[] = ['id' => (string) $message['id'], 'threadId' => isset($message['threadId']) ? (string) $message['threadId'] : null,
                        'labelIds' => array_values(array_map('strval', (array) ($message['labelIds'] ?? [])))];
                }
            }
            $deleted = [];
            foreach ((array) ($record['messagesDeleted'] ?? []) as $gone) {
                if (isset($gone['message']['id'])) {
                    $deleted[] = (string) $gone['message']['id'];
                }
            }
            $records[] = ['id' => (string) ($record['id'] ?? ''), 'messages' => $messages, 'deleted' => $deleted];
        }

        return ['records' => $records, 'next' => $data['nextPageToken'] ?? null, 'historyId' => (string) ($data['historyId'] ?? $start)];
    }

    /** @return array{historyId:string, email:string} */
    public static function profile(): array
    {
        $data = self::get('profile');

        return ['historyId' => (string) ($data['historyId'] ?? ''), 'email' => (string) ($data['emailAddress'] ?? '')];
    }

    /**
     * A message's headers and labels, without its body: what the hourly check decides on. By default only its headers
     * (format metadata, 20 quota units): files then lists only an email that is itself an invitation, and parts is
     * false. With $parts, its parts' types and file names too (META_FIELDS; Gmail counts that as a whole email, 60
     * units): files lists every part with a file name, and every calendar part (an invitation sent inline has none).
     * from is the sender's address in small letters; content_type and content_class are the email's own (small
     * letters, without parameters), which say whether it may carry a file (MailSieve::mayHoldFiles).
     *
     * @return array{id:string, thread_id:?string, labels:list<string>, at:?int, from:string, from_name:string, subject:string, message_id:?string, in_reply_to:?string, references:?string, list_unsubscribe:?string, content_type:string, content_class:string, parts:bool, files:list<array{name:string, mime:string}>}
     */
    public static function meta(string $id, bool $parts = false): array
    {
        $query = $parts
            ? ['format' => 'full', 'fields' => self::META_FIELDS]
            : http_build_query(['format' => 'metadata', 'fields' => self::HEADER_FIELDS]).'&'.implode('&', array_map(fn ($h) => 'metadataHeaders='.rawurlencode($h), self::META_HEADERS));
        $data = self::get('messages/'.rawurlencode($id), $query);
        $payload = (array) ($data['payload'] ?? []);
        $headers = [];
        foreach ((array) ($payload['headers'] ?? []) as $header) {
            $headers[mb_strtolower((string) ($header['name'] ?? ''))] ??= (string) ($header['value'] ?? '');
        }
        [$name, $address] = self::sender($headers['from'] ?? '');
        $type = mb_strtolower(trim((string) strtok(($headers['content-type'] ?? '') !== '' ? $headers['content-type'] : (string) ($payload['mimeType'] ?? ''), ';')));
        $files = [];
        $walk = function (array $part) use (&$walk, &$files): void {
            $file = trim((string) ($part['filename'] ?? ''));
            $mime = mb_strtolower((string) ($part['mimeType'] ?? ''));
            if ($file !== '' || in_array($mime, self::CALENDAR_TYPES, true)) {
                $files[] = ['name' => $file, 'mime' => $mime];
            }
            foreach ((array) ($part['parts'] ?? []) as $child) {
                $walk((array) $child);
            }
        };
        if ($parts) {
            $walk($payload);
        } elseif (in_array($type, self::CALENDAR_TYPES, true)) {
            $files[] = ['name' => '', 'mime' => $type]; // the whole email is an invitation
        }

        return [
            'id' => (string) ($data['id'] ?? $id),
            'thread_id' => isset($data['threadId']) ? (string) $data['threadId'] : null,
            'labels' => array_values(array_map('strval', (array) ($data['labelIds'] ?? []))),
            'at' => isset($data['internalDate']) ? intdiv((int) $data['internalDate'], 1000) : null,
            'from' => $address,
            'from_name' => $name,
            'subject' => (string) ($headers['subject'] ?? ''),
            'message_id' => $headers['message-id'] ?? null,
            'in_reply_to' => $headers['in-reply-to'] ?? null,
            'references' => $headers['references'] ?? null,
            'list_unsubscribe' => $headers['list-unsubscribe'] ?? null,
            'content_type' => $type,
            'content_class' => mb_strtolower(trim((string) ($headers['content-class'] ?? ''))),
            'parts' => $parts,
            'files' => $files,
        ];
    }

    /** @return list<array> Gmail's labels: {id, name, type, …} */
    public static function labels(): array
    {
        return array_values((array) (self::get('labels')['labels'] ?? []));
    }

    /** Make a label ({name, labelListVisibility, messageListVisibility, color}); returns Gmail's answer with its id. */
    public static function createLabel(array $body): array
    {
        return self::post('labels', $body);
    }

    /** Add and take off labels on messages, 1,000 at a time (Gmail's most for one call). */
    public static function modifyMessages(array $ids, array $add, array $remove): void
    {
        foreach (array_chunk(array_values(array_unique($ids)), 1000) as $chunk) {
            self::post('messages/batchModify', array_filter(['ids' => $chunk, 'addLabelIds' => array_values($add), 'removeLabelIds' => array_values($remove)], fn ($v) => $v !== []));
        }
    }

    /** "Alex Smith <alex@example.test>" as [name, address in small letters]; a bare address has no name. */
    private static function sender(string $from): array
    {
        $from = trim($from);
        if (preg_match('/^(.*?)\s*<([^<>\s]+@[^<>\s]+)>\s*$/u', $from, $m)) {
            return [trim($m[1], " \t\"'"), mb_strtolower($m[2])];
        }
        if (preg_match('/[^\s<>"]+@[^\s<>"]+/u', $from, $m)) {
            return ['', mb_strtolower(trim($m[0], '.,;'))];
        }

        return [$from, ''];
    }
}
