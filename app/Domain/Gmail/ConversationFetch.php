<?php

namespace App\Domain\Gmail;

use App\Domain\Jobs\Opportunities;
use App\Models\GmailMessage;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * The rest of a job's email conversations (Stage M, M4). For an email kept and linked to a job (not cancelled, finished
 * no more than 120 days ago), the other messages in its Gmail conversation are kept too: a client's "PO attached" often
 * answers your own email, and isn't found by any search for the job. Once a day per conversation at most, three
 * conversations a run, newest first. Sent mail, drafts, spam, bin, chats and your own messages are left alone.
 *
 * Keeping a message never links it: JobGatherer proposes it for the job ("In the same email conversation as …"), and
 * only a firm rule (the job's PO number in it) links, as for any email.
 */
final class ConversationFetch
{
    /** Conversations fetched in one run. */
    public const PER_RUN = 3;

    /** A conversation is looked at again after this many hours at the soonest. */
    public const AGAIN_HOURS = 24;

    /** Jobs whose conversations are followed: finished no more than this many days ago. */
    public const DAYS = 120;

    /** Labels whose messages are never kept from a conversation. */
    public const NOT = ['SENT', 'DRAFT', 'SPAM', 'TRASH', 'CHAT'];

    public function __construct(private GmailScanner $scanner, private GmailDrafts $drafts) {}

    /**
     * Fetch up to $limit conversations and keep their new messages. Stops early at $until (the change check's deadline).
     *
     * @return int conversations fetched
     */
    public function run(int $limit = self::PER_RUN, ?int $checkId = null, ?CarbonInterface $until = null): int
    {
        $fetched = 0;
        $own = null;
        foreach ($this->threads($limit) as $thread) {
            if ($until !== null && CarbonImmutable::now()->greaterThanOrEqualTo($until)) {
                break;
            }
            $messages = $this->drafts->withTimeout(15)->thread($thread, 'metadata');
            $fetched++;
            foreach ($messages ?? [] as $m) {
                $id = (string) ($m['id'] ?? '');
                if ($id === '' || array_intersect($m['labels'] ?? [], self::NOT) !== []
                    || GmailMessage::query()->where('message_id', $id)->exists()) {
                    continue;
                }
                $own ??= Opportunities::ownAddresses();
                if (isset($own[self::address((string) ($m['headers']['from'] ?? ''))])) {
                    continue;
                }
                $this->scanner->store($id, 'thread', 'same_conversation', $checkId);
            }
            // Looked at (a conversation gone from Gmail too): not again for a day.
            GmailMessage::query()->where('thread_id', $thread)->update(['thread_checked_at' => CarbonImmutable::now()]);
        }

        return $fetched;
    }

    /**
     * The conversations to look at: those of kept emails linked to a job worth following, not looked at in the last day;
     * newest first, one each.
     *
     * @return list<string>
     */
    public function threads(int $limit = self::PER_RUN): array
    {
        if ($limit < 1) {
            return [];
        }

        return GmailMessage::query()
            ->join('documents', 'documents.id', '=', 'gmail_messages.document_id')
            ->join('work_jobs', 'work_jobs.id', '=', 'documents.work_job_id')
            ->whereNotNull('gmail_messages.thread_id')->where('gmail_messages.thread_id', '!=', '')
            ->whereNull('documents.parent_id')
            ->where('work_jobs.status', '!=', 'cancelled')
            ->whereDate('work_jobs.ends_on', '>=', CarbonImmutable::today()->subDays(self::DAYS)->toDateString())
            ->where(fn ($q) => $q->whereNull('gmail_messages.thread_checked_at')
                ->orWhere('gmail_messages.thread_checked_at', '<', CarbonImmutable::now()->subHours(self::AGAIN_HOURS)))
            ->orderByDesc('gmail_messages.sent_at')->orderByDesc('gmail_messages.id')
            ->limit(max(50, $limit * 10))
            ->pluck('gmail_messages.thread_id')
            ->unique()->take($limit)->values()->all();
    }

    /** The address in a From header ("Alex Smith <alex@acme.example.test>"), lower case. */
    private static function address(string $from): string
    {
        if (preg_match('/<([^>]+)>/', $from, $m) === 1) {
            $from = $m[1];
        }

        return strtolower(trim($from, " \t\"'"));
    }
}
