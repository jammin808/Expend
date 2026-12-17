<?php

namespace App\Domain\Google;

use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * What a Gmail API call costs in Google's quota units (developers.google.com/workspace/gmail/api/reference/quota, as of
 * 1 May 2026, checked 17 Dec 2026): Gmail allows 6,000 units a minute for one user. A whole email (format full, raw or
 * html) costs three times its headers (metadata or minimal): messages.get 60 or 20, drafts.get 60 or 20, threads.get
 * 120 or 40. Calls to other Google services cost nothing here (they have their own quotas).
 *
 * GoogleAuth counts every try it sends, so the hourly check and each PO search can keep to a share of the minute's
 * allowance (GoogleAuth::within) and leave the rest for the next run. What each run held and spent is kept for a minute
 * (lastMinute()), so a run that starts while others ran in the last 60 seconds (a job's search, the hourly check and a
 * Check now, in any process) takes no more than what's left of Gmail's 6,000.
 */
final class GmailQuota
{
    /** The runs of the last minute: id => [when (Unix time), units held or spent]. */
    private const RECENT_KEY = 'gmail-units-last-minute';

    /** Gmail's limit for one user, a minute. */
    public const PER_USER_PER_MINUTE = 6000;

    /**
     * The hourly check's share (GmailChangeCheck), and one job's PO search or job search's (GatherFromGmail). The check
     * queues the searches a minute apart (PoSearch::SPACING_SECONDS), so a check and a search, or two searches, that
     * meet in one minute still keep under Gmail's 6,000.
     */
    public const CHECK_UNITS = 3500;

    public const SEARCH_UNITS = 2000;

    private const API = 'gmail.googleapis.com/gmail/v1/users/me/';

    /** @param  array<string, mixed>|string  $query */
    public static function cost(string $method, string $url, array|string $query = []): int
    {
        $at = strpos($url, self::API);
        if ($at === false) {
            return 0;
        }
        $rest = substr($url, $at + strlen(self::API));
        $path = (string) strtok($rest, '?');
        $method = strtoupper($method);
        // The format asked for, in the query or in the URL itself.
        $format = self::format($query) ?? (str_contains($rest, '?') ? self::format(substr($rest, strpos($rest, '?') + 1)) : null);
        $light = in_array($format, ['metadata', 'minimal'], true);

        return match (true) {
            $path === 'profile' => 1,
            $path === 'history' => 2,
            $path === 'labels' => $method === 'POST' ? 5 : 1,
            str_starts_with($path, 'labels/') => $method === 'GET' ? 1 : 5,
            $path === 'messages' => $method === 'POST' ? 100 : 5,
            $path === 'messages/batchModify', $path === 'messages/batchDelete' => 50,
            $path === 'messages/send' => 100,
            str_contains($path, '/attachments/') => 20,
            str_ends_with($path, '/modify') => str_starts_with($path, 'threads/') ? 10 : 5,
            str_starts_with($path, 'messages/') => $method === 'DELETE' ? 10 : ($light ? 20 : 60),
            $path === 'threads' => 10,
            str_starts_with($path, 'threads/') => $method === 'DELETE' ? 20 : ($format === 'full' || $format === null ? 120 : 40),
            $path === 'drafts' => $method === 'POST' ? 10 : 5,
            $path === 'drafts/send' => 100,
            str_starts_with($path, 'drafts/') => match ($method) {
                'DELETE' => 10,
                'PUT' => 15,
                default => $light ? 20 : 60,
            },
            default => 5,
        };
    }

    /** The units runs spent in the last 60 seconds, or hold while they run (0 when the cache can't say). */
    public static function lastMinute(): int
    {
        return array_sum(array_column(self::recent(), 1));
    }

    /** A run starting now holds $units until it ends (spent()): its id. */
    public static function hold(int $units): string
    {
        $id = bin2hex(random_bytes(8));
        self::keep($id, $units);

        return $id;
    }

    /** The run is over: it counts what it spent instead of what it held, from now (a minute after its last call at most). */
    public static function spent(string $id, int $units): void
    {
        self::keep($id, $units);
    }

    private static function keep(string $id, int $units): void
    {
        try {
            $recent = self::recent();
            $recent[$id] = [now()->getTimestamp(), max(0, $units)];
            Cache::put(self::RECENT_KEY, $recent, 120);
        } catch (Throwable $e) {
            report($e); // the run keeps its own share all the same
        }
    }

    /** @return array<string, array{0: int, 1: int}> */
    private static function recent(): array
    {
        try {
            $recent = Cache::get(self::RECENT_KEY);
        } catch (Throwable $e) {
            report($e);

            return [];
        }
        $since = now()->getTimestamp() - 60;

        return array_filter(is_array($recent) ? $recent : [], fn ($r) => is_array($r) && (int) ($r[0] ?? 0) > $since);
    }

    /** @param  array<string, mixed>|string  $query  the format asked for (Gmail's default, full, is null) */
    private static function format(array|string $query): ?string
    {
        if (is_string($query)) {
            parse_str($query, $parsed);
            $query = $parsed;
        }
        $format = $query['format'] ?? null;

        return is_string($format) ? strtolower($format) : null;
    }
}
