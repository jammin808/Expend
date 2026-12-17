<?php

namespace App\Domain\Jobs;

use App\Domain\Intel\Cycle\MorningReport;
use App\Domain\Telegram\QuietHours;
use App\Domain\Telegram\Telegram;
use App\Domain\Verification\Verifier;
use App\Models\Document;
use App\Models\Invoice;
use App\Models\Setting;
use App\Models\WorkJob;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * "PO found": the one Telegram message the Gmail check adds. When Expend's own rules link a job's PO (an email, or the
 * PDF in it), you're told once: "PO 4471 found for Arena load-in", with Open the job, and for a job that's done, Check
 * the invoice (its draft) or Draft the invoice (a one-tap press that only makes a draft). A PO you linked yourself never
 * sends anything, and nor does one already told (by the job and document, or by the job and PO number, so the same PO
 * arriving twice is told once).
 *
 * The first sweep after deploy only notes the POs already linked (every document the rules had linked to a job, read
 * as a PO or not yet), so you aren't flooded and an old PO read later isn't news. With Telegram not paired the
 * POs are noted and nothing is sent. In the quiet hours (21:00–08:00) nothing is sent and nothing noted: the first
 * check after 08:00 sends. At most 3 messages a sweep; the rest go next time. One whose answer from Telegram didn't
 * come in time is noted as told all the same (it may have arrived, and the job shows its PO either way), and the rest
 * wait. Called at the end of the Gmail check and of each job's PO search (GatherFromGmail).
 */
final class PoFound
{
    /** Messages sent in one sweep at most. */
    public const MAX = 3;

    /** Jobs looked at: not cancelled, and finished no more than this many days ago. */
    public const DAYS = 120;

    /** How long a told PO is remembered (the setting po_found_told is pruned after this). */
    public const KEEP_DAYS = 400;

    /** Messages sent. */
    public function sweep(): int
    {
        $lock = Cache::lock('po-found', 60);
        if (! $lock->get()) {
            return 0;
        }
        try {
            return $this->sweepLocked();
        } finally {
            $lock->release();
        }
    }

    private function sweepLocked(): int
    {
        $told = self::told();
        $found = $this->found();
        $fresh = $found->reject(fn (array $f) => collect($f['keys'])->contains(fn (string $k) => isset($told[$k])))->values();

        // The first sweep after deploy: what's linked already is noted, and nothing is sent. That's every document the
        // rules had linked to a job by then (and the files in it), not only the POs read as such: one whose PDF is read
        // later is old news too.
        if (! Setting::get('po_found_seeded')) {
            self::remember($told, $fresh->concat(self::linkedAlready()));
            Setting::put('po_found_seeded', true);

            return 0;
        }
        if ($fresh->isEmpty()) {
            return 0;
        }
        // Telegram not paired: noted, so pairing later doesn't send old news.
        $chat = Setting::get('telegram_chat_id');
        if (! $chat || ! Telegram::token()) {
            self::remember($told, $fresh);

            return 0;
        }
        if (QuietHours::now()) {
            return 0;
        }

        $sent = 0;
        foreach ($fresh->take(self::MAX) as $f) {
            // Inside a run's time (Telegram::within): one not sent now isn't noted, so the next run tells it.
            if (! Telegram::hasTime()) {
                break;
            }
            $ok = false;
            try {
                // Buttons refused: the words alone (they have no link or address to take out).
                $ok = Telegram::sendRows($chat, $f['text'], $f['rows']) || Telegram::sendRows($chat, $f['text'], []);
            } catch (ConnectionException $e) {
                // Sent, but no answer in time: Telegram may well have taken it, so it's noted as told rather than told
                // twice. One that never reached Telegram (no connection, or a timeout while connecting) waits for the
                // next run. Either way, the rest do.
                if (self::mayHaveArrived($e)) {
                    $sent++;
                    self::remember($told, collect([$f]));
                }

                break;
            } catch (Throwable $e) {
                report($e);
            }
            if ($ok) {
                $sent++;
                // Noted at once, so a sweep that stops half way never tells the same PO twice.
                self::remember($told, collect([$f]));
            }
        }

        return $sent;
    }

    /**
     * Whether a call to Telegram that failed may still have reached it: only when it timed out waiting for the answer,
     * once connected (cURL's "Operation timed out after … milliseconds with … bytes received"). Every other failure
     * never left: "Failed to connect", "Could not resolve", "Connection timed out", "Connection timeout after",
     * "SSL connection timeout", "Failed to resolve host … with timeout", "Resolving timed out".
     */
    public static function mayHaveArrived(ConnectionException $e): bool
    {
        return preg_match('/Operation timed out after \d+ milliseconds with \d+ (?:out of -?\d+ )?bytes received/i', $e->getMessage()) === 1;
    }

    /**
     * The POs Expend's rules have linked to jobs worth telling about: each with its keys, its words and its buttons.
     *
     * @return Collection<int, array{keys: list<string>, text: string, rows: list<list<array>>}>
     */
    private function found(): Collection
    {
        $jobs = WorkJob::query()->where('status', '!=', 'cancelled')
            ->whereDate('ends_on', '>=', CarbonImmutable::today()->subDays(self::DAYS)->toDateString())
            ->orderBy('id')->get();
        if ($jobs->isEmpty()) {
            return collect();
        }
        $status = PoStatus::forJobs($jobs);
        $out = collect();
        foreach ($jobs as $job) {
            $docId = $status[$job->id]['po']['document_id'] ?? null;
            if ($docId === null) {
                continue;
            }
            $document = Document::query()->find($docId);
            if (! $document || ! self::linkedByRules($document, $job)) {
                continue;
            }
            $number = self::number($job, $document, $status[$job->id]['po']['number'] ?? null);
            $keys = [$job->id.':'.$document->id];
            if ($number !== null && ($n = JobFinder::normalisePo($number)) !== null) {
                $keys[] = $job->id.':po:'.$n;
            }
            $title = MorningReport::clean(mb_substr((string) $job->title, 0, 120));
            $out->push([
                'keys' => $keys,
                'text' => ($number !== null ? self::label($number)." found for {$title}" : "PO found for {$title}"),
                'rows' => self::rows($job, $status[$job->id]['invoice'] ?? null),
            ]);
        }

        return $out;
    }

    /**
     * The documents Expend's rules have linked to the jobs looked at, with the email each is in and the files in it, as
     * keys under that job: noted by the first sweep so a PO linked before deploy, read only later, isn't told as found
     * (found() keys a PO by the job and the email or file PoStatus picks, which can be the email when only its PDF was
     * linked to that job).
     *
     * @return Collection<int, array{keys: list<string>}>
     */
    private static function linkedAlready(): Collection
    {
        $jobIds = WorkJob::query()->where('status', '!=', 'cancelled')
            ->whereDate('ends_on', '>=', CarbonImmutable::today()->subDays(self::DAYS)->toDateString())->pluck('id');
        $linked = Document::query()->whereIn('work_job_id', $jobIds)->where('job_linked_by', 'rules')->get(['id', 'parent_id', 'work_job_id']);
        $files = Document::query()->whereIn('parent_id', $linked->pluck('id'))->get(['id', 'parent_id']);
        $jobOf = $linked->pluck('work_job_id', 'id');

        return $linked->map(fn (Document $d) => ['keys' => array_values(array_filter([$d->work_job_id.':'.$d->id, $d->parent_id ? $d->work_job_id.':'.$d->parent_id : null]))])
            ->concat($files->map(fn (Document $d) => ['keys' => [$jobOf[$d->parent_id].':'.$d->id]]))->values();
    }

    /** "PO 4471"; a number typed with its own "PO" ("PO-4471", "PO#4471", "P.O. 4471") is shown as it is. */
    public static function label(string $number): string
    {
        return preg_match('/^\s*P\.?\s?O\b|^\s*PO(?=[-#:\d])/i', $number) === 1 ? trim($number) : 'PO '.$number;
    }

    /**
     * Whether Expend's own rules linked this PO to the job: the document, the email holding it or the PO in it linked
     * to the job by 'rules', and none of them by you.
     */
    private static function linkedByRules(Document $document, WorkJob $job): bool
    {
        $family = collect([$document]);
        if ($document->parent_id) {
            $family->push(Document::query()->find($document->parent_id));
        }
        $family = $family->merge(Document::query()->where('parent_id', $document->id)->get())->filter()
            ->filter(fn (Document $d) => (int) $d->work_job_id === (int) $job->id);

        return $family->contains(fn (Document $d) => $d->job_linked_by === 'rules')
            && ! $family->contains(fn (Document $d) => $d->job_linked_by === 'you');
    }

    /**
     * The number to show: the job's own, else the number read from the document only when it's in the document's text
     * (a number read by the AI alone is never shown), else none.
     */
    private static function number(WorkJob $job, Document $document, ?string $read): ?string
    {
        if (filled($job->po_number)) {
            return trim((string) $job->po_number);
        }
        if (! filled($read)) {
            return null;
        }
        $texts = collect([$document->text, $document->email_subject])
            ->merge(Document::query()->where('parent_id', $document->id)->pluck('text'))
            ->filter(fn ($t) => is_string($t) && $t !== '');
        foreach ($texts as $text) {
            if (Verifier::poInText($text, (string) $read)) {
                return trim((string) $read);
            }
        }

        return null;
    }

    /**
     * Open the job, and for a job that's done: Check the invoice (its draft), or Draft the invoice when it has none and
     * isn't invoiced yet. Nothing more once it's invoiced.
     *
     * @param  array{id: int, number: ?string, status: string}|null  $invoiced
     * @return list<list<array>>
     */
    private static function rows(WorkJob $job, ?array $invoiced): array
    {
        $rows = [[['url' => url('/jobs/'.$job->id), 'text' => 'Open the job']]];
        if ($job->status !== 'done' || $invoiced !== null) {
            return $rows;
        }
        $draft = Invoice::query()->where('work_job_id', $job->id)->where('status', 'draft')->orderByDesc('id')->value('id');
        $rows[] = $draft !== null
            ? [['url' => url('/invoices/'.$draft), 'text' => 'Check the invoice']]
            : [['Draft the invoice', 'job_invoice', (string) $job->id]];

        return $rows;
    }

    /** @return array<string, string> key => the date it was told (or noted) */
    private static function told(): array
    {
        $told = Setting::get('po_found_told');

        return is_array($told) ? $told : [];
    }

    /**
     * Note POs as told, and forget those noted more than KEEP_DAYS ago.
     *
     * @param  array<string, string>  $told
     * @param  Collection<int, array{keys: list<string>}>  $found
     */
    private static function remember(array &$told, Collection $found): void
    {
        $today = CarbonImmutable::today()->toDateString();
        foreach ($found as $f) {
            foreach ($f['keys'] as $key) {
                $told[$key] = $today;
            }
        }
        $since = CarbonImmutable::today()->subDays(self::KEEP_DAYS)->toDateString();
        $told = array_filter($told, fn ($date) => is_string($date) && $date >= $since);
        Setting::put('po_found_told', $told);
    }
}
