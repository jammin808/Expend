<?php

namespace App\Jobs;

use App\Domain\Gmail\GmailScanner;
use App\Domain\Google\GmailQuota;
use App\Domain\Google\GoogleAuth;
use App\Domain\Jobs\JobGatherer;
use App\Domain\Jobs\PoFound;
use App\Domain\Jobs\PoSearch;
use App\Domain\Telegram\Telegram;
use App\Models\WorkJob;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Search Gmail for one job's emails and POs, keep what's found, then match it to the job again. Your Sent mail is left
 * out (-in:sent): an email you sent isn't the client's PO or booking, and your own invoices would match every job.
 *
 * A job whose PO is still looked for (PoSearch::inScope) gets the PO passes (the exact PO number, PO words from the
 * client, then this search); any other job gets this search alone, as before. Then "PO found" is sent for a PO that
 * linked by the rules (PoFound::sweep). The whole run keeps to 45 seconds (PoSearch::BUDGET_SECONDS: every Gmail and
 * Telegram call in it, so a hung call can't reach the job's 90-second timeout) and to 2,000 of Gmail's quota units
 * (GmailQuota::SEARCH_UNITS); a search cut short keeps what it kept and the next one carries on. The hourly check
 * dispatches it on the reads queue with its run's id, a minute apart; after job edits and on Look again it's
 * dispatched as before.
 */
class GatherFromGmail implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 90;

    public function __construct(public int $jobId, public ?int $checkId = null) {}

    public function uniqueId(): string
    {
        return (string) $this->jobId;
    }

    public function handle(GmailScanner $scanner, JobGatherer $gatherer): void
    {
        $until = CarbonImmutable::now()->addSeconds(PoSearch::BUDGET_SECONDS);

        Telegram::within($until, fn () => GoogleAuth::within($until, fn () => $this->search($scanner, $gatherer), GmailQuota::SEARCH_UNITS));
    }

    private function search(GmailScanner $scanner, JobGatherer $gatherer): void
    {
        $job = WorkJob::query()->with('client')->find($this->jobId);
        $query = $job ? self::query($job) : null;
        if (! $job) {
            return;
        }
        $gathered = false;
        if (PoSearch::inScope($job)) {
            try {
                $result = app(PoSearch::class)->run($job, $this->checkId);
                $gathered = $result['gathered'];
                $state = ['gmail' => 'done', 'gmail_found' => $result['found'], 'gmail_new' => $result['new'], 'gmail_at' => now()->format('Y-m-d H:i'), 'gmail_error' => null];
            } catch (Throwable $e) {
                report($e);
                $state = ['gmail' => 'failed', 'gmail_error' => mb_substr($e->getMessage(), 0, 300), 'gmail_at' => now()->format('Y-m-d H:i')];
            }
        } elseif ($query) {
            try {
                $result = $scanner->scanQuery($query);
                $state = ['gmail' => 'done', 'gmail_found' => $result['found'], 'gmail_new' => $result['new'], 'gmail_at' => now()->format('Y-m-d H:i'), 'gmail_error' => null];
            } catch (Throwable $e) {
                report($e);
                $state = ['gmail' => 'failed', 'gmail_error' => mb_substr($e->getMessage(), 0, 300), 'gmail_at' => now()->format('Y-m-d H:i')];
            }
        } else {
            return;
        }
        if (! $gathered) {
            $gatherer->gather($job, false);
        }
        $job->refresh();
        $job->forceFill(['gather_state' => $state + (array) $job->gather_state])->save();

        try {
            app(PoFound::class)->sweep(); // only while there's time for a message (Telegram::within): else the next check's
        } catch (Throwable $e) {
            report($e); // "PO found" waits for the next check
        }
    }

    /**
     * The job's Gmail search (JobGatherer::gmailQuery), leaving out your Sent mail. gmailQuery leaves it out itself (so
     * the job page shows the search as run); this makes sure of it for a search made some other way.
     */
    public static function query(WorkJob $job): ?string
    {
        $query = JobGatherer::gmailQuery($job);
        if ($query === null) {
            return null;
        }

        return preg_match('/(^|\s)-in:sent(\s|$)/', $query) ? $query : $query.' -in:sent';
    }
}
