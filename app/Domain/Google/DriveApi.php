<?php

namespace App\Domain\Google;

use App\Models\Setting;

/**
 * Google Drive, read only, through the one Google sign-in (GoogleAuth::request). Expend opens only files attached to
 * calendar entries that look like work (the attachment fetcher decides which); it never changes anything in Drive.
 */
final class DriveApi
{
    /** Open files attached to calendar entries, such as call sheets. */
    public const READ = 'https://www.googleapis.com/auth/drive.readonly';

    /** A wider grant that also counts. */
    public const FULL = 'https://www.googleapis.com/auth/drive';

    public const BASE = 'https://www.googleapis.com/drive/v3/files/';

    /** Google Docs, Sheets and Slides: no bytes of their own, exported as PDF instead. */
    public const EXPORTS = [
        'application/vnd.google-apps.document',
        'application/vnd.google-apps.spreadsheet',
        'application/vnd.google-apps.presentation',
    ];

    public const META_FIELDS = 'id,name,mimeType,size,modifiedTime,capabilities/canDownload';

    public static function canRead(): bool
    {
        return Setting::get('gmail_refresh_token') !== null && GoogleAuth::allows(self::READ);
    }

    /**
     * A file's name, type, size, last change and whether you may download it.
     *
     * @return array<string, mixed>
     */
    public static function meta(string $fileId, ?int $timeout = null): array
    {
        return GoogleAuth::request('GET', self::BASE.rawurlencode($fileId), ['fields' => self::META_FIELDS, 'supportsAllDrives' => 'true'], null, [], $timeout)->json() ?? [];
    }

    /** A file's bytes (files.get alt=media). */
    public static function download(string $fileId, ?int $timeout = null): string
    {
        return GoogleAuth::request('GET', self::BASE.rawurlencode($fileId), ['alt' => 'media', 'supportsAllDrives' => 'true'], null, [], $timeout)->body();
    }

    /** A Google Doc, Sheet or Slides file as PDF (files.export; Google's limit is 10 MB). */
    public static function export(string $fileId, string $mime = 'application/pdf', ?int $timeout = null): string
    {
        return GoogleAuth::request('GET', self::BASE.rawurlencode($fileId).'/export', ['mimeType' => $mime], null, [], $timeout)->body();
    }
}
