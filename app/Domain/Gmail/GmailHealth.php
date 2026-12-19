<?php

namespace App\Domain\Gmail;

use App\Domain\Google\GoogleAuth;
use App\Domain\Invoices\InvoiceEmails;
use App\Domain\Telegram\QuietHours;
use App\Domain\Telegram\Telegram;
use App\Models\MailCheck;
use App\Models\Setting;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * Whether Expend can see your Gmail (Stage M, M7): Gmail's own token and scopes only (a later stage judges Calendar and
 * Drive apart). Its state feeds the Health finding health.gmail, and the once-only Telegram message "Expend can't see
 * your Gmail", sent outside quiet hours by the hourly check and the morning invoice nudges, once per episode (until a
 * check works and clears it: InvoiceEmails::clearBlind).
 *
 * In order: ended (Google ended the connection: it was connected, and its refresh token is gone), no_gmail (connected
 * for the calendar only, since Stage C: Google's Gmail box left unticked, so no Gmail permission at all), blind (Gmail turned
 * Expend away: InvoiceEmails::cantSee), scope (read only: no labels or drafts; with drafts set when an invoice waits in
 * drafts Expend can't check, which holds back "not sent" though reading Gmail works), stale (no check has finished
 * for 3 hours, counted from when Gmail was last connected if that's later), behind (kept work mail waiting for the hourly reading allowance for over 24 hours).
 */
final class GmailHealth
{
    /** A check that hasn't finished for this long has stopped. */
    public const STALE_HOURS = 3;

    /** Kept work mail waiting this long for the hourly reading allowance is worth saying. */
    public const BEHIND_HOURS = 24;

    public const TZ = 'Europe/London';

    /**
     * What's wrong with Expend's view of your Gmail, or null when nothing is.
     *
     * @return array{kind:'ended'|'no_gmail'|'scope'|'blind'|'stale'|'behind', since:?string, why:?string, count?:int, drafts?:bool}|null
     */
    public static function state(): ?array
    {
        if (! GmailClient::configured()) {
            return null;
        }
        $blind = InvoiceEmails::cantSee();
        if (! GmailClient::connected()) {
            $last = Setting::get('gmail_last_result');
            $endedBefore = is_array($last) && ($last['ok'] ?? true) === false && preg_match('/invalid_grant|Google ended/i', (string) ($last['message'] ?? '')) === 1;
            if (! Setting::get('gmail_account') && ! $endedBefore) {
                return null; // never connected, or disconnected by you (a connection from before the account was kept counts by its last result)
            }

            return ['kind' => 'ended', 'since' => $blind['since'] ?? (is_array($last) ? ($last['at'] ?? null) : null), 'why' => $blind['why'] ?? null];
        }
        // Connected for the calendar only (Gmail's box left unticked at the sign-in): Expend can't read Gmail at all.
        if (! GmailClient::canRead()) {
            return ['kind' => 'no_gmail', 'since' => $blind['since'] ?? null, 'why' => null];
        }
        // Read only, with an invoice waiting in drafts it can't check: reading Gmail works (POs are still looked for), only
        // the drafts can't be seen.
        if ($blind !== null && self::draftsOnly($blind)) {
            return ['kind' => 'scope', 'since' => $blind['since'] ?? null, 'why' => null, 'drafts' => true];
        }
        if ($blind !== null) {
            return ['kind' => 'blind', 'since' => $blind['since'] ?? null, 'why' => $blind['why'] ?? null];
        }
        if (! GmailClient::canModify()) {
            return ['kind' => 'scope', 'since' => null, 'why' => null];
        }
        $last = MailCheck::query()->whereIn('status', ['done', 'partial'])->latest('started_at')->latest('id')->first();
        $at = $last ? ($last->finished_at ?? $last->started_at) : null;
        // Counted from when Gmail was last connected, if that's later: the checks while it wasn't connected (or Google
        // had ended it) couldn't finish, and connecting again gives the next one its hour.
        $connected = Setting::get('gmail_connected_at');
        $connected = is_string($connected) && $connected !== '' ? CarbonImmutable::parse($connected) : null;
        if ($at !== null && $connected !== null && $connected->gt($at)) {
            $at = $connected;
        }
        if ($at !== null && $at->lt(now()->subHours(self::STALE_HOURS))) {
            $newest = MailCheck::query()->where('status', '!=', 'running')->where('started_at', '>=', $at)->latest('started_at')->latest('id')->first();

            return ['kind' => 'stale', 'since' => $at->toIso8601String(), 'why' => $newest !== null && ! in_array($newest->status, ['done', 'partial'], true) ? $newest->error : null];
        }
        $waiting = AutoReads::waiting();
        if ($waiting['count'] > 0 && $waiting['oldest'] !== null && $waiting['oldest']->lt(now()->subHours(self::BEHIND_HOURS))) {
            return ['kind' => 'behind', 'since' => $waiting['oldest']->toIso8601String(), 'why' => null, 'count' => $waiting['count']];
        }

        return null;
    }

    /**
     * The Health finding's title and detail for a state.
     *
     * @return array{title:string, detail:string}
     */
    public static function words(array $state): array
    {
        $since = isset($state['since']) && $state['since'] ? CarbonImmutable::parse($state['since'])->setTimezone(self::TZ) : null;
        $button = GoogleAuth::BUTTON;

        return match ($state['kind']) {
            'ended' => [
                'title' => 'Gmail not connected'.($since ? ' since '.$since->format('j M') : ''),
                'detail' => 'Google ended Expend’s Gmail access (it was taken back, or your Google app is in Testing, which ends it after 7 days). '
                    .'Until you connect it again, Expend can’t look for POs, see replies to invoices or put drafts in Gmail. Press '.$button.' in Settings › Integrations.',
            ],
            'no_gmail' => [
                'title' => 'Gmail not allowed'.($since ? ' since '.$since->format('j M') : ''),
                'detail' => 'Google didn’t allow Expend to read your email, so it can’t look for POs, see replies to invoices or put drafts in Gmail. '
                    .'Press '.$button.' in Settings › Integrations and tick “'.GoogleAuth::WORDS[GmailClient::SCOPE].'”.',
            ],
            'blind' => [
                'title' => 'Expend can’t see your Gmail'.($since ? ' since '.$since->format('j M') : ''),
                'detail' => 'Gmail turned Expend away ('.InvoiceEmails::reason((string) ($state['why'] ?? 'it didn’t let it in')).'). '
                    .'Until it can see it, Expend won’t look for POs or say an invoice wasn’t sent. Press '.$button.' in Settings › Integrations.',
            ],
            'scope' => ($state['drafts'] ?? false) ? [
                'title' => 'Gmail can only be read'.($since ? ' since '.$since->format('j M') : ''),
                'detail' => 'Expend reads your Gmail and still looks for POs, but it can’t check its drafts, so it can’t tell whether the invoice waiting there went. '
                    .'Until it can, it won’t say it wasn’t sent. Press '.$button.' and allow Expend to change your email: it only ever adds its own labels and drafts.',
            ] : [
                'title' => 'Gmail can only be read',
                'detail' => 'Expend can read your Gmail but can’t add its labels or write drafts there. Press '.$button
                    .' and allow Expend to change your email: it only ever adds its own labels and drafts.',
            ],
            'stale' => [
                'title' => 'Gmail not checked since '.($since ? $since->format('j M, H:i') : 'a while'),
                'detail' => 'Expend looks at your Gmail every hour, and the last check didn’t finish'
                    .(($state['why'] ?? null) ? ': '.InvoiceEmails::reason((string) $state['why']) : '')
                    .'. It tries again by itself; press Check now in Settings › Integrations to try at once.',
            ],
            default => [
                'title' => ($n = (int) ($state['count'] ?? 0)).' work '.($n === 1 ? 'email' : 'emails').' not read yet',
                'detail' => 'Expend reads up to '.AutoReads::PER_HOUR.' work emails an hour with AI, so it doesn’t spend your monthly limit on a burst of mail. '
                    .'The oldest has waited since '.($since ? $since->format('j M') : 'yesterday').'. They’re read by themselves; open one to read it now.',
            ],
        };
    }

    /** The once-only Telegram message's words, or null when Expend can see your Gmail. */
    public static function message(): ?string
    {
        $blind = InvoiceEmails::cantSee();
        if ($blind === null) {
            return null;
        }
        $since = isset($blind['since']) ? ' since '.CarbonImmutable::parse($blind['since'])->setTimezone(self::TZ)->format('j M') : '';
        if (GmailClient::connected() && ! GmailClient::canRead()) {
            return 'Google didn’t allow Expend to read your email'.$since.', so it can’t look for POs or tell whether invoices went. '
                .'Until it can, it won’t say they weren’t sent.';
        }
        if (self::draftsOnly($blind)) {
            return 'Expend can read your Gmail but can’t check its drafts'.$since.', so it can’t tell whether the invoice waiting there went. '
                .'It still looks for POs. Until it can see the drafts, it won’t say the invoice wasn’t sent.';
        }

        return 'Expend can’t see your Gmail'.$since.' ('.InvoiceEmails::reason((string) ($blind['why'] ?? 'Gmail didn’t let it in')).'), '
            .'so it can’t look for POs or tell whether invoices went. Until it can, it won’t say they weren’t sent.';
    }

    /**
     * Whether "can't see Gmail" is only about drafts: connected (reading works), but only to read, with an invoice
     * waiting in drafts it can't check (InvoiceEmails::checkAll's reason).
     */
    private static function draftsOnly(array $blind): bool
    {
        return GmailClient::connected() && ! GmailClient::canModify() && ($blind['why'] ?? null) === InvoiceEmails::CANT_WRITE_DRAFTS;
    }

    /** The message's one button: to the Gmail card in Settings. */
    public static function buttons(): array
    {
        return [[['url' => url('/settings/integrations#gmail'), 'text' => 'Reconnect Gmail']]];
    }

    /**
     * Say "Expend can't see your Gmail" on Telegram once per episode: only outside quiet hours, only to a paired chat,
     * only when it hasn't been said since it began. Returns whether it was sent.
     */
    public static function tellOnce(): bool
    {
        $blind = InvoiceEmails::cantSee();
        if ($blind === null || ($blind['told'] ?? false) || QuietHours::now()) {
            return false;
        }
        $chat = Setting::get('telegram_chat_id');
        if (! $chat || ! Telegram::token()) {
            return false;
        }
        try {
            $sent = Telegram::sendRows($chat, (string) self::message(), self::buttons());
        } catch (Throwable $e) {
            report($e);

            return false;
        }
        if ($sent) {
            Setting::put(InvoiceEmails::BLIND_SETTING, ['told' => true] + $blind);
        }

        return $sent;
    }
}
