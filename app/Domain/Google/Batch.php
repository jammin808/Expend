<?php

namespace App\Domain\Google;

use Illuminate\Support\Str;
use LogicException;

/**
 * Several Google API calls in one request (multipart/mixed, developers.google.com/workspace/calendar/api/guides/batch).
 * Each part is one call with its own answer: Google may run them in any order, and one failing doesn't stop the
 * others. The batch itself goes through GoogleAuth::request (its deadlines, its one refresh after a 401, its waits after
 * "too many"); as a write it's never sent twice after no answer. At most 50 parts a batch.
 */
final class Batch
{
    public const MAX_PARTS = 50;

    /**
     * Send the parts and give each part's answer by its id. A part Google didn't answer comes back as status 0.
     *
     * @param  list<array{id:string, method:string, path:string, body:?array}>  $parts
     * @return array<string, array{status:int, body:mixed, reason:?string}>
     */
    public static function send(string $url, array $parts, ?int $timeout = null): array
    {
        if ($parts === []) {
            return [];
        }
        if (count($parts) > self::MAX_PARTS) {
            throw new LogicException('A batch holds at most '.self::MAX_PARTS.' calls.');
        }
        $boundary = 'batch_'.Str::random(24);
        $response = GoogleAuth::request('POST', $url, [], null, ['Content-Type' => 'multipart/mixed; boundary='.$boundary], $timeout, self::build($parts, $boundary));
        $answers = self::parse($response->body(), (string) $response->header('Content-Type'));

        $out = [];
        foreach ($parts as $part) {
            $out[$part['id']] = $answers[$part['id']] ?? ['status' => 0, 'body' => null, 'reason' => null];
        }

        return $out;
    }

    /** The multipart body: one application/http part per call, each named by its Content-ID. */
    public static function build(array $parts, string $boundary): string
    {
        $body = '';
        foreach ($parts as $part) {
            $id = (string) $part['id'];
            if ($id === '' || preg_match('/[\s<>]/', $id)) {
                throw new LogicException('A batch part needs a plain id.');
            }
            $body .= '--'.$boundary."\r\n"
                ."Content-Type: application/http\r\n"
                .'Content-ID: <'.$id.">\r\n\r\n"
                .strtoupper((string) $part['method']).' '.$part['path']." HTTP/1.1\r\n";
            if (($part['body'] ?? null) !== null) {
                $json = json_encode($part['body'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                $body .= "Content-Type: application/json; charset=UTF-8\r\n\r\n".$json."\r\n";
            } else {
                $body .= "\r\n";
            }
        }

        return $body.'--'.$boundary."--\r\n";
    }

    /**
     * Read Google's multipart answer: each part's Content-ID (response-{id}), its HTTP status and its JSON body (and
     * Google's reason on a failure).
     *
     * @return array<string, array{status:int, body:mixed, reason:?string}>
     */
    public static function parse(string $body, string $contentType): array
    {
        if (! preg_match('/boundary="?([^";]+)"?/i', $contentType, $m)) {
            return [];
        }
        $boundary = $m[1];
        $out = [];
        foreach (explode('--'.$boundary, $body) as $chunk) {
            $chunk = ltrim($chunk, "\r\n");
            if ($chunk === '' || str_starts_with($chunk, '--')) {
                continue;
            }
            [$outer, $inner] = self::split($chunk);
            if (! preg_match('/^Content-ID:\s*<?(?:response-)?([^>\r\n]+)>?/mi', $outer, $id)) {
                continue;
            }
            [$head, $content] = self::split($inner);
            if (! preg_match('#^HTTP/[\d.]+\s+(\d{3})#', ltrim($head), $status)) {
                continue;
            }
            $content = rtrim($content, "\r\n");
            $json = $content === '' ? null : json_decode($content, true);
            $reason = null;
            if (is_array($json) && isset($json['error'])) {
                $reason = data_get($json, 'error.errors.0.reason') ?? data_get($json, 'error.status');
                $reason = is_string($reason) ? $reason : null;
            }
            $out[trim($id[1])] = ['status' => (int) $status[1], 'body' => $json ?? ($content === '' ? null : $content), 'reason' => $reason];
        }

        return $out;
    }

    /** Headers and the rest, split at the first blank line (CRLF or LF). */
    private static function split(string $text): array
    {
        $parts = preg_split("/\r?\n\r?\n/", $text, 2);

        return [$parts[0] ?? '', $parts[1] ?? ''];
    }
}
