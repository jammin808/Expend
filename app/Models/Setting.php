<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;

/**
 * Simple key/value settings. Keys listed in ENCRYPTED are stored encrypted (credentials, private feed URLs).
 */
class Setting extends Model
{
    public const ENCRYPTED = ['calendar_ics_url', 'anthropic_api_key', 'imap_password', 'telegram_bot_token', 'telegram_webhook_secret', 'business_bank_details', 'google_client_secret', 'gmail_refresh_token', 'gmail_access_token', 'smtp_password', 'starling_token'];

    public const DEFAULTS = [
        'home_postcode' => null,
        'scottish_taxpayer' => false,
        // Making Tax Digital for Income Tax: the tax year HMRC accepted you as a volunteer for the new penalties from
        // (their confirmation letter), the tax year an exemption from MTD runs from, and whether HMRC treat the earlier
        // requirements as never imposed. They decide which penalties apply. mtd_exempt is the old tick with no year
        // (read as exempt from 2026-27); saving Settings replaces it.
        'mtd_volunteer_from' => null,
        'mtd_exempt_from' => null,
        'mtd_exempt_never_required' => false,
        'mtd_exempt' => false,
        // Weeks you were self-employed (and aged 16 to State Pension age) in each year with compulsory Class 2 National
        // Insurance, e.g. ['2022-23' => 30]. A year not listed counts as 52 weeks, a full year.
        'class2_weeks' => [],
        'calendar_ics_url' => null,
        'overnight_near_miles' => 12,
        'overnight_far_miles' => 40,
        'early_start' => '08:00',
        'late_finish' => '22:00',
        // Stations you often work at (the NEC's and the Coventry arena's): a train, coach or flight to or from one on a day
        // with no job in Expend is yours to check, not personal (TravelDays::journey). Whole names, any case.
        'travel_work_stations' => ['Birmingham International', 'Coventry Arena'],
        'ai_suggestions' => true,
        'job_finder_auto' => true,
        'ai_extraction' => 'on_demand',
        'mileage_threshold_scope' => 'all_vehicles',
        'ai_model' => 'claude-opus-5-5',
        'ai_effort' => 'medium',
        'ai_monthly_cap_usd' => 40,
        'ai_web_research' => true,
        'own_names' => [],
        'own_other_accounts' => [],
        'business_name' => null,
        'business_address' => null,
        'business_email' => null,
        'business_bank_details' => null,
        'invoice_prefix' => 'INV-',
        'invoice_terms_days' => 30,
        'imap_host' => null,
        'imap_port' => 993,
        'imap_username' => null,
        'imap_password' => null,
        'allowed_senders' => [],
        'telegram_bot_token' => null,
        'telegram_webhook_secret' => null,
        'telegram_chat_id' => null,
        'telegram_pairing_code' => null,
        'anthropic_api_key' => null,
        // The nightly cycle (docs/intelligence-cycle.md 3.3 and 6): off (the old nightly schedule only), shadow (a
        // trial: it only looks and records what it would do) or on. Switched with php artisan ledger:cycle mode.
        'intel_cycle' => 'off',
        // Its AI: at most this much a night (USD), and the share of the monthly cap it never uses (the assistant's).
        'intel_ai_night_usd' => 1.5,
        'intel_ai_reserve_pct' => 30,
        // Critical findings sent to Telegram at once: at most this many a day.
        'intel_alerts_per_day' => 3,
        // The morning report: when it's sent (London time), and full (titles and amounts) or counts (counts and a link).
        'intel_report_time' => '07:30',
        'intel_report_detail' => 'full',
        // A business cost over this (in pence) with no receipt or document is a finding (cost.no_receipt).
        'intel_receipt_threshold_pence' => 10000,
        // How prominent each kind of finding is: {code: {level: raised|lowered|demoted, at, reason?}}. Your raise and
        // lower on the to-do page, and kinds demoted by their false alarms (Intel\DetectorLevels).
        'intel_detector_levels' => [],
        // How the forwarding mailbox last went, {ok, at, error?}: written by ledger:fetch-email when it changes, read by
        // the health check (health.mailbox), which never repeats the error.
        'mailbox_last_result' => null,
        // Audit events record where they came from: the channel (web, Telegram, the schedule), the correlation that ties
        // an action to its knock-on changes, and the nightly run (hashed the second way, v2: AuditLog::hashFor()). On
        // from M7: M6 is the oldest release that reads v2, so roll back no further than M6 (docs/intelligence-cycle.md 3.1).
        'intel_audit_context' => true,
        // The tax pot (Tax\TaxPot): the Starling Space or savings goal you keep tax in, {account_uid, kind: goal|space,
        // uid, name}, chosen in Settings › Integrations; and its balance when last read, {ok: true, pence, currency, name,
        // at} or {ok: false, error: scope|missing|failed, at}.
        'tax_pot_space' => null,
        'tax_pot_balance' => null,
        // Jobs the "finished yesterday: invoice it?" message has been sent for, {job id: date sent}, so it's sent once
        // (ledger:job-finished; pruned after 400 days).
        'job_finished_told' => [],
        // Every scope Google granted at the last sign-in (Google\GoogleAuth::complete); gmail_scopes keeps its Gmail part.
        'google_scopes' => [],
        // The hourly Gmail check (Gmail\GmailChangeCheck): its place in Gmail's change log (Gmail's history id, as text),
        // and kept emails still to fetch, a list of {id, reason, check} (at most 200).
        'gmail_history_id' => null,
        'gmail_check_backlog' => [],
        // Whether the replies and remittances among mail kept before a look-back (the release before's, or before a
        // rollback) are still to be caught up (Invoices\MailEvents::catchUp): set by the look-back, cleared once done.
        'mail_events_catch_up' => false,
        // Expend's own Gmail label "Expend/Needs you": your switch, Gmail's id for it and the Google account that id is
        // in (small letters), and how it last went ({at, ok, message, deleted_by_you}) for the line in Settings › Integrations.
        'gmail_label_needs_you' => true,
        'gmail_needs_you_label_id' => null,
        'gmail_needs_you_label_account' => null,
        'gmail_needs_you_status' => null,
        // "PO found" on Telegram: what it was sent for, {"{job}:{doc}" or "{job}:po:{number}": date} (pruned after 400
        // days), and whether the first run has marked the POs already linked as told without sending.
        'po_found_told' => [],
        'po_found_seeded' => false,
        // Expend's drafts left in a Google account you connected before, by account (small letters): {account:
        // {invoice_emails: [ids], po_requests: [ids]}}. Connecting that account again opens them again
        // (Listeners\ResetGmailCursors).
        'gmail_drafts_elsewhere' => [],
        // Expend's drafts in an account connected again that it no longer wants (the invoice sent another way, voided or
        // paid, a newer draft in its place, or a newer reminder sent since), by account (small letters): {account: [ids]},
        // taken out by the invoice check while that account is the one connected (InvoiceEmails::tidyBack).
        'gmail_drafts_back' => [],
        // When Gmail was last connected (Google\GoogleAuth::complete): Gmail Health counts a stopped check from then.
        'gmail_connected_at' => null,
        // Forwarded emails the mailbox couldn't store: {Message-ID: {tries, at, subject, error}}, pruned after 30 days.
        'mailbox_failures' => [],
        // The calendar (Stage C): when it was last read ('Y-m-d H:i', London time), and how the last run went, {ok, mode
        // (api | ics), message, at, changed}, for Settings and the health check (Calendar\CalendarReader).
        'calendar_synced_at' => null,
        'calendar_last_result' => null,
        // Expend's own "Expend" calendar in Google: your switch (it's written only while this is on and Google allows
        // calendar.app.created), the id Google gave it, and how the last write went, {ok, message, at, inserted, updated,
        // deleted, failed}.
        'own_calendar_on' => true,
        'own_calendar_id' => null,
        'own_calendar_result' => null,
        // The Expend calendar Expend made in each Google account it was connected to, {account (lower case): calendar id},
        // so going back to an account picks its own calendar up again instead of making a second one.
        'own_calendar_ids' => [],
        // Late-payment charges (Stage T, Invoices\BankRate): the Bank Rate the daily check (ledger:bank-rate) confirmed
        // from the Bank of England for each reference date, {Y-m-d: {pct, row_date, checked_at}}, and how its last check
        // went, {ok, at, error?, mismatch?: [{date, file, boe}]}. Neither is secret; neither is yours to set.
        'bank_rate_checked' => [],
        'bank_rate_last_check' => null,
    ];

    protected $primaryKey = 'key';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['key', 'value'];

    /** @var array<string, ?string>|null  stored values read inside remembering(), by key (null: not set) */
    private static ?array $memo = null;

    public static function get(string $key, mixed $default = null): mixed
    {
        if (self::$memo !== null && array_key_exists($key, self::$memo)) {
            $value = self::$memo[$key];
        } else {
            $value = static::query()->find($key)?->value;
            if (self::$memo !== null) {
                self::$memo[$key] = $value;
            }
        }
        if ($value === null) {
            return $default ?? (self::DEFAULTS[$key] ?? null);
        }

        $raw = in_array($key, self::ENCRYPTED, true) ? Crypt::decryptString($value) : $value;

        return json_decode($raw, true);
    }

    public static function put(string $key, mixed $value): void
    {
        $json = json_encode($value);
        $stored = $value === null ? null : (in_array($key, self::ENCRYPTED, true) ? Crypt::encryptString($json) : $json);
        static::query()->updateOrCreate(['key' => $key], ['value' => $stored]);
        if (self::$memo !== null) {
            unset(self::$memo[$key]);
        }
    }

    /**
     * Inside remembering(): read these settings now, in one query, so each later get() of them reads no more (one not
     * set is remembered as not set). Outside it, nothing is done.
     *
     * @param  list<string>  $keys
     */
    public static function preload(array $keys): void
    {
        if (self::$memo === null) {
            return;
        }
        $keys = array_values(array_diff(array_unique($keys), array_keys(self::$memo)));
        if ($keys === []) {
            return;
        }
        $stored = static::query()->whereIn('key', $keys)->pluck('value', 'key')->all();
        foreach ($keys as $key) {
            self::$memo[$key] = $stored[$key] ?? null;
        }
    }

    /**
     * Run $work reading each setting from the database once (a setting saved meanwhile is read afresh). For work that
     * reads the same settings many times, such as the penalty estimate, which asks about Making Tax Digital for every
     * year. Only for the length of the call, so a long-running process never keeps a stale value.
     *
     * @template T
     *
     * @param  callable():T  $work
     * @return T
     */
    public static function remembering(callable $work): mixed
    {
        $outer = self::$memo === null;
        self::$memo ??= [];
        try {
            return $work();
        } finally {
            if ($outer) {
                self::$memo = null;
            }
        }
    }

    /** @return array<string, mixed> all settings except encrypted ones (those report only whether they're set). */
    public static function publicAll(): array
    {
        $out = [];
        foreach (self::DEFAULTS as $key => $default) {
            $out[$key] = in_array($key, self::ENCRYPTED, true) ? (static::get($key) !== null) : static::get($key, $default);
        }

        return $out;
    }
}
