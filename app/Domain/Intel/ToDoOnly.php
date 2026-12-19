<?php

namespace App\Domain\Intel;

/**
 * Findings that stay on the to-do list. NOT_ALERTED codes are never sent as a Telegram alert (RecommendAlerts), but
 * still appear wherever to-do items already do: the to-do list, the morning report, /todo and the Monday digest.
 * CODES and GROUPS never go to Telegram at all (no alert, not in the morning report's message, not in the digest):
 * the to-do list and the overnight report page only.
 *
 * codes() and groups() add what config('intel.todo_only_codes') and config('intel.todo_only_groups') list: for tests
 * only, as there is no config file for them.
 */
final class ToDoOnly
{
    /** A reply about an unpaid invoice, a remittance email: to-do items, never an alert (Stage M, M9). */
    public const NOT_ALERTED = ['invoice.reply', 'invoice.remittance'];

    /**
     * Never on Telegram: Stage C's calendar changes, POs on an entry's day and files not shared (the owner's choice), and
     * Stage C's two calendar health items: Expend's own calendar not updating and a calendar or Drive permission missing.
     * (health.calendar, the calendar not read for two hours, reached Telegram before Stage C and still does.) Stage T's
     * Bank Rate check (health.bank_rate): Stage T sends no new Telegram message.
     */
    public const CODES = ['calendar.job_changed', 'calendar.po_entry', 'calendar.file_unshared', 'health.own_calendar', 'health.calendar_access', 'health.bank_rate'];

    /** Whole to-do groups never on Telegram: "From your calendar". */
    public const GROUPS = ['calendar'];

    /** @return list<string> */
    public static function codes(): array
    {
        return array_values(array_unique([...self::CODES, ...(array) config('intel.todo_only_codes', [])]));
    }

    /** @return list<string> */
    public static function groups(): array
    {
        return array_values(array_unique([...self::GROUPS, ...(array) config('intel.todo_only_groups', [])]));
    }

    /** @return list<string> every code never sent as an alert */
    public static function notAlerted(): array
    {
        return array_values(array_unique([...self::NOT_ALERTED, ...self::codes()]));
    }

    /** Whether a to-do item or finding ({code?, group?}) may be shown on Telegram. */
    public static function onTelegram(array $item): bool
    {
        return ! in_array($item['code'] ?? null, self::codes(), true) && ! in_array($item['group'] ?? null, self::groups(), true);
    }
}
