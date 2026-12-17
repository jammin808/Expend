<?php

namespace App\Domain\Telegram;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Nothing is sent to Telegram on its own between 21:00 and 08:00, London time (InvoiceNudges, the Gmail message, "PO
 * found", and later stages). Answers to what you asked in the chat aren't held back.
 */
final class QuietHours
{
    public const FROM = 21;

    public const UNTIL = 8;

    public const TZ = 'Europe/London';

    /** Whether it's quiet now. */
    public static function now(): bool
    {
        return self::at(CarbonImmutable::now());
    }

    /** Whether a time is in the quiet hours (whatever its time zone). */
    public static function at(CarbonInterface $time): bool
    {
        $hour = CarbonImmutable::instance($time)->setTimezone(self::TZ)->hour;

        return $hour >= self::FROM || $hour < self::UNTIL;
    }
}
