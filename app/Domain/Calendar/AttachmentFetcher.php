<?php

namespace App\Domain\Calendar;

use App\Domain\Documents\DocumentIntake;
use App\Domain\Google\DriveApi;
use App\Domain\Google\GoogleAuth;
use App\Domain\Google\GoogleError;
use App\Domain\Jobs\JobFinder;
use App\Models\CalendarAttachment;
use App\Models\CalendarEvent;
use App\Models\Document;
use App\Models\Setting;
use App\Models\WorkJob;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Files attached to calendar entries (call sheets in Google Drive), fetched into Expend as documents (C2). Only from
 * entries that look like work: on a job, an open possible job, or with a client's domain among its organiser and
 * guests, and within 30 days back to 120 ahead. Others wait (skipped, not_work) and are fetched once the entry is work.
 *
 * One file: its details from Drive first. One your account can't open is not_shared (a to-do item asks you to get it
 * forwarded); over 30 MB, or a Google Doc too big to export, is too_big; videos, audio, folders and Google types with
 * nothing to read (forms, sites) are skipped. Google Docs, Sheets and Slides come as PDF, anything else as it is. The
 * document goes on the entry's job only when you or the rules put the entry on it (a link the AI guessed leaves the file
 * unlinked, for the job finder to propose), through JobFinder::linkDocument, so "Not this" works as for any document.
 * A file seen again is fetched again only when Drive says it changed (a new document; the old one stays).
 *
 * Without Drive allowed (drive.readonly) nothing is asked of Google: files are no_access. At most PER_RUN files a run,
 * within BUDGET seconds, one run at a time (the lock). Never changes anything in Drive.
 */
final class AttachmentFetcher
{
    /** Files asked of Drive in one run, at most. */
    public const PER_RUN = 10;

    /** Tries for a file that failed for another reason. */
    public const TRIES = 3;

    /** Seconds one run may take with Google. */
    public const BUDGET = 60;

    /** A fetched file is asked about again (has it changed?) at most once in this many hours. */
    public const RECHECK_HOURS = 24;

    public const LOCK = 'calendar:files';

    /** Set for an hour when Google said Drive isn't switched on: the calendar runs don't queue a fetch meanwhile. */
    public const OFF = 'calendar:files:off';

    /** Google Drive isn't switched on in the owner's Google Cloud project. */
    public const SWITCHED_OFF = 'Google Drive isn’t switched on for Expend’s Google project. Switch on “Google Drive API” in Google Cloud (APIs & Services), then press Sync now.';

    /** Google's reasons for "your account can't open this file". */
    private const NOT_SHARED = ['notFound', 'insufficientFilePermissions', 'forbidden', 'cannotDownloadFile', 'appNotAuthorizedToFile', 'domainPolicy', 'cannotExportFile'];

    private const FOLDER = 'application/vnd.google-apps.folder';

    private int $asked = 0;

    private ?string $stopped = null;

    public function __construct(private ?JobFinder $finder = null, private ?DocumentIntake $intake = null)
    {
        $this->finder ??= app(JobFinder::class);
        $this->intake ??= app(DocumentIntake::class);
    }

    /**
     * One run: the files waiting (and, now and then, those to look at again), at most PER_RUN asked of Drive.
     *
     * @return array{busy: bool, fetched: int, asked: int, stopped: ?string}
     */
    public function run(): array
    {
        $lock = Cache::lock(self::LOCK, 600);
        if (! $lock->get()) {
            return ['busy' => true, 'fetched' => 0, 'asked' => 0, 'stopped' => null];
        }
        try {
            $fetched = GoogleAuth::within(CarbonImmutable::now()->addSeconds(self::BUDGET), fn () => $this->work());

            return ['busy' => false, 'fetched' => $fetched, 'asked' => $this->asked, 'stopped' => $this->stopped];
        } finally {
            $lock->release();
        }
    }

    /**
     * Whether a run has anything to do: files waiting or to try again; with $recheck also files left for later (not
     * work yet, not allowed yet, fetched a day ago).
     */
    public static function due(bool $recheck = false): bool
    {
        if (Cache::has(self::OFF)) {
            return false; // Drive isn’t switched on: asked again in an hour, or when you press Sync now
        }
        if (self::rows('waiting')->exists() || self::rows('failed')->exists()) {
            return true;
        }

        return $recheck && (self::rows('not_work')->exists() || (DriveApi::canRead() && self::rows('no_access')->exists()) || self::rows('stale')->exists());
    }

    /**
     * For Settings: how many files were fetched and how many your account can't open, whether Drive is allowed, and
     * the words when Google said Drive isn't switched on.
     *
     * @return array{allowed: bool, fetched: int, not_shared: int, error: ?string}
     */
    public static function summary(): array
    {
        $live = fn () => DB::table('calendar_attachments')->whereNull('gone_at');
        $error = $live()->where('error', self::SWITCHED_OFF)->exists() ? self::SWITCHED_OFF : null;

        return ['allowed' => DriveApi::canRead(), 'fetched' => $live()->where('status', 'fetched')->count(), 'not_shared' => $live()->where('status', 'not_shared')->count(), 'error' => $error];
    }

    private function work(): int
    {
        $fetched = 0;
        $canRead = DriveApi::canRead();
        $groups = ['waiting', 'failed', ...($canRead ? ['no_access'] : []), 'not_work', 'stale'];
        foreach ($groups as $group) {
            foreach (self::rows($group)->orderBy('id')->limit(200)->get() as $file) {
                if ($this->stopped !== null) {
                    return $fetched;
                }
                try {
                    $fetched += $this->one($file, $canRead) ? 1 : 0;
                } catch (Throwable $e) {
                    report($e);
                    $this->set($file, ['status' => 'failed', 'tries' => $file->tries + 1, 'error' => mb_substr('Couldn’t keep it: '.$e->getMessage(), 0, 300)]);
                }
            }
        }

        return $fetched;
    }

    /** @return Builder<CalendarAttachment> */
    private static function rows(string $group)
    {
        $q = CalendarAttachment::query()->whereNull('gone_at');

        return match ($group) {
            'waiting' => $q->where('status', 'waiting'),
            'failed' => $q->where('status', 'failed')->where('tries', '<', self::TRIES),
            'no_access' => $q->where('status', 'no_access'),
            'not_work' => $q->where('status', 'skipped')->where('skipped_why', 'not_work'),
            'stale' => $q->where('status', 'fetched')->where('updated_at', '<', CarbonImmutable::now()->subHours(self::RECHECK_HOURS)->format('Y-m-d H:i:s'))
                ->whereIn('event_key', CalendarEvent::query()->whereNotNull('event_key')
                    ->whereBetween('starts_at', [CarbonImmutable::now()->subDays(31)->format('Y-m-d H:i:s'), CarbonImmutable::now()->addDays(121)->format('Y-m-d H:i:s')])
                    ->select('event_key')),
        };
    }

    /** One file. True when a new document came of it. */
    private function one(CalendarAttachment $file, bool $canRead): bool
    {
        $entry = ChangeFacts::entryOf($file);
        $fetchedBefore = $file->status === 'fetched';
        if (! $fetchedBefore && self::nothingToRead((string) $file->mime)) {
            $this->set($file, ['status' => 'skipped', 'skipped_why' => 'kind']);

            return false;
        }
        if ($entry === null || ! ChangeFacts::inWindow($entry) || ! ChangeFacts::isWork($entry)) {
            if (! $fetchedBefore) {
                $this->set($file, ['status' => 'skipped', 'skipped_why' => 'not_work']);
            } else {
                $this->set($file, []); // looked at: not again for a day
            }

            return false;
        }
        if (! $canRead) {
            $this->set($file, ['status' => 'no_access', 'skipped_why' => null]);

            return false;
        }
        // The same file on another entry (a weekly entry's call sheet, a crew handbook on several jobs), fetched or checked
        // within the day: that copy is used, with no Drive call.
        $twin = CalendarAttachment::query()->where('file_id', $file->file_id)->where('id', '!=', $file->id)->where('status', 'fetched')->whereNotNull('document_id')
            ->where('updated_at', '>=', CarbonImmutable::now()->subHours(self::RECHECK_HOURS)->format('Y-m-d H:i:s'))->orderByDesc('fetched_at')->orderByDesc('id')->first();
        $document = $twin === null ? null : Document::query()->find($twin->document_id);
        if ($document !== null) {
            $this->link($document, $entry);
            $this->set($file, ['status' => 'fetched', 'skipped_why' => null, 'document_id' => $document->id, 'fetched_at' => $twin->fetched_at?->format('Y-m-d H:i:s') ?? now()->format('Y-m-d H:i:s'),
                'drive_modified_at' => $twin->drive_modified_at?->format('Y-m-d H:i:s'), 'tries' => 0, 'error' => null]);

            return false;
        }
        if ($this->asked >= self::PER_RUN) {
            // Enough for one run: a file that's now work waits for the next (left as it is when it was waiting or failed).
            if (in_array($file->status, ['skipped', 'no_access'], true)) {
                $this->set($file, ['status' => 'waiting', 'skipped_why' => null]);
            }

            return false;
        }

        $this->asked++;
        try {
            $meta = DriveApi::meta($file->file_id);
            $mime = (string) ($meta['mimeType'] ?? $file->mime ?? '');
            if (self::nothingToRead($mime) || (str_starts_with($mime, 'application/vnd.google-apps.') && ! in_array($mime, DriveApi::EXPORTS, true))) {
                $this->set($file, ['status' => 'skipped', 'skipped_why' => 'kind', 'mime' => mb_substr($mime, 0, 120)]);

                return false;
            }
            if (($meta['capabilities']['canDownload'] ?? true) === false) {
                $this->set($file, ['status' => 'not_shared', 'error' => null]);

                return false;
            }
            if ((int) ($meta['size'] ?? 0) > DocumentIntake::MAX_BYTES) {
                $this->set($file, ['status' => 'too_big', 'error' => null]);

                return false;
            }
            $modified = isset($meta['modifiedTime']) ? CarbonImmutable::parse((string) $meta['modifiedTime'])->utc() : null;
            if ($fetchedBefore && $file->document_id !== null && $modified !== null && $file->drive_modified_at?->equalTo($modified)) {
                $this->set($file, ['error' => null]); // unchanged

                return false;
            }
            $export = in_array($mime, DriveApi::EXPORTS, true);
            $bytes = $export ? DriveApi::export($file->file_id) : DriveApi::download($file->file_id);
        } catch (GoogleError $e) {
            $this->trouble($file, $e);

            return false;
        } catch (ConnectionException) {
            $this->set($file, ['status' => 'failed', 'tries' => $file->tries + 1, 'error' => 'Google Drive didn’t answer in time.']);
            $this->stopped = 'slow';

            return false;
        }

        $name = trim((string) ($meta['name'] ?? '')) ?: (string) $file->title;
        if ($export && ! str_ends_with(mb_strtolower($name), '.pdf')) {
            $name .= '.pdf';
        }
        $document = $this->intake->store($bytes, $name, $export ? 'application/pdf' : ($mime !== '' ? $mime : null), 'drive', [
            'received_at' => $modified?->format('Y-m-d H:i:s') ?? now(),
            'external_id' => $file->file_id.'@'.($modified?->format('Y-m-d\TH:i:s\Z') ?? ''),
            'reason' => 'calendar_file',
        ]);
        $this->link($document, $entry);
        $new = $document->id !== $file->document_id;
        $this->set($file, ['status' => 'fetched', 'skipped_why' => null, 'document_id' => $document->id, 'fetched_at' => now()->format('Y-m-d H:i:s'),
            'drive_modified_at' => $modified?->format('Y-m-d H:i:s'), 'tries' => 0, 'error' => null]);

        return $new;
    }

    /**
     * The file goes on the entry's job when you or the rules put the entry on it (the same entry, the same file: not a
     * guess). An entry the AI put on a job leaves it unlinked. A "Not this" on the document is kept (linkDocument). A
     * document already on a job stays there: the same file on another job's entry (a client's crew handbook, the call
     * sheet on every week of a repeating entry) never moves it (only you move a document from one job to another).
     */
    private function link(Document $document, CalendarEvent $entry): void
    {
        $link = ChangeFacts::link($entry->event_key ?? $entry->key());
        if ($link === null || ! in_array($link->linked_by, ['you', 'rules'], true) || $document->work_job_id !== null) {
            return;
        }
        $job = WorkJob::query()->find($link->work_job_id);
        if ($job === null || $job->status === 'cancelled') {
            return;
        }
        $this->finder->linkDocument($document, $job, 'rules', true, null, 'Attached to your calendar entry “'.$entry->summary.'”, which is on this job');
    }

    /** What Google's refusal means for this file, and whether the run goes on. */
    private function trouble(CalendarAttachment $file, GoogleError $e): void
    {
        $message = mb_strtolower($e->getMessage());
        $scope = $e->reason === 'ACCESS_TOKEN_SCOPE_INSUFFICIENT' || ($e->reason === 'insufficientPermissions' && str_contains($message, 'scope'));
        $off = $e->status === 403 && ($e->reason === 'accessNotConfigured' || str_contains($message, 'has not been used') || str_contains($message, 'is disabled'));
        if ($e->reason === 'invalid_grant' || $e->reason === 'not_connected' || $e->status === 401) {
            $this->stopped = 'ended'; // M's path says so (Health, Settings); the file waits

            return;
        }
        if ($e->rateLimited) {
            $this->stopped = 'slow';

            return;
        }
        if ($scope) {
            // Taken back in your Google account: nothing more is asked of Drive until you allow it again.
            Setting::put('google_scopes', array_values(array_diff((array) Setting::get('google_scopes'), [DriveApi::READ, DriveApi::FULL])));
            $this->set($file, ['status' => 'no_access', 'error' => null]);
            $this->stopped = 'scope';

            return;
        }
        if ($off) {
            $this->set($file, ['error' => self::SWITCHED_OFF]);
            Cache::put(self::OFF, true, now()->addHour());
            $this->stopped = 'off';

            return;
        }
        if ($e->status === 403 && $e->reason === 'exportSizeLimitExceeded') {
            $this->set($file, ['status' => 'too_big', 'error' => null]);

            return;
        }
        if ($e->status === 404 || ($e->status === 403 && (in_array($e->reason, self::NOT_SHARED, true) || $e->reason === 'insufficientPermissions'))) {
            $this->set($file, ['status' => 'not_shared', 'error' => null]);

            return;
        }
        $this->set($file, ['status' => 'failed', 'tries' => $file->tries + 1, 'error' => mb_substr($e->getMessage(), 0, 300)]);
    }

    /** Videos, audio and folders: nothing Expend can read. */
    private static function nothingToRead(string $mime): bool
    {
        return str_starts_with($mime, 'video/') || str_starts_with($mime, 'audio/') || $mime === self::FOLDER;
    }

    /** The row's bookkeeping, written as it is (a copy, not a decision: not audited). */
    private function set(CalendarAttachment $file, array $changes): void
    {
        $changes['updated_at'] = now()->format('Y-m-d H:i:s');
        DB::table('calendar_attachments')->where('id', $file->id)->update($changes);
        $file->forceFill($changes);
    }
}
