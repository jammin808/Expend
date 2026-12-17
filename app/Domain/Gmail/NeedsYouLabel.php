<?php

namespace App\Domain\Gmail;

use App\Domain\Audit\AuditLog;
use App\Domain\Google\GoogleError;
use App\Domain\Invoices\InvoiceEmails;
use App\Domain\Invoices\MailEvents;
use App\Domain\Jobs\Opportunities;
use App\Domain\Jobs\PoFound;
use App\Domain\Jobs\PoStatus;
use App\Domain\Todo\Dismissals;
use App\Domain\Todo\TodoList;
use App\Models\Document;
use App\Models\GmailFlag;
use App\Models\GmailMessage;
use App\Models\JobFind;
use App\Models\Opportunity;
use App\Models\Setting;
use App\Models\WorkJob;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * Expend's own Gmail label "Expend/Needs you" (Stage M, M8): on the emails behind open to-do items (a reply about an
 * unpaid invoice, a remittance, a possible PO for a job with none, an offer of work to answer or a booking with no job
 * yet), and on every email Expend kept in the same conversation. It comes off when the item is dealt with or marked
 * not relevant (a snooze keeps it: the item is still open). Only ever on an email Expend kept (gmail_messages) from the
 * Google account it reads now (a different account connected since never gets the old one's ids, nor a label made for
 * nothing); it never moves, archives or reads anything else. Every change is audited as the system's.
 *
 * Your switch in Settings (gmail_label_needs_you) turns it off; off, the label is taken off what Expend put it on,
 * once. If you delete the label in Gmail, Expend takes that as "stop": the switch goes off and the label isn't made
 * again until you turn it back on.
 */
final class NeedsYouLabel
{
    public const LABEL = 'Expend/Needs you';

    /** Gmail's own palette: orange, white text. */
    public const COLOUR = ['backgroundColor' => '#ffad47', 'textColor' => '#ffffff'];

    /** The Google account the kept label id is in. */
    private const ACCOUNT_SETTING = 'gmail_needs_you_label_account';

    /** What Settings and the audit say when you deleted the label in Gmail. */
    public const DELETED = 'You deleted the label in Gmail';

    public static function on(): bool
    {
        return Setting::get('gmail_label_needs_you') !== false;
    }

    /** Your switch is on, the connection can add labels, and Gmail lets Expend in. */
    public static function enabled(): bool
    {
        return self::on() && GmailClient::canModify() && InvoiceEmails::cantSee() === null;
    }

    /**
     * The emails that want the label, each with the to-do items that want it. Only emails Expend kept.
     *
     * @return array<string, list<string>> Gmail message id => to-do keys
     */
    public static function wanted(): array
    {
        $want = [];
        $own = []; // emails wanted for a possible PO: the label isn't carried to the rest of their conversation
        $keep = fn (string $key) => Dismissals::hiddenNow($key) !== 'dismissed';
        $put = function (string $id, string $key) use (&$want) {
            $want[$id] ??= [];
            if (! in_array($key, $want[$id], true)) {
                $want[$id][] = $key;
            }
        };

        // Replies about unpaid invoices and remittances (M9).
        foreach (MailEvents::open()['events'] as $e) {
            $key = $e->todoKey();
            if ($e->gmail_message_id && $keep($key)) {
                $put((string) $e->gmail_message_id, $key);
            }
        }

        // A possible PO (a document proposed for a job) for a job on the "No PO" list that still wants one: not invoiced,
        // and not finished more than PoFound::DAYS ago. Only an email that may be a PO (read as one, or PO words in its
        // subject or a file's name), and not one on another job: a newsletter or call sheet the job search proposed, or
        // another job's PO, needs nothing from you.
        $finds = JobFind::query()->where('type', 'document')->where('status', 'possible')->get(['work_job_id', 'ref']);
        if ($finds->isNotEmpty()) {
            $since = CarbonImmutable::today()->subDays(PoFound::DAYS)->toDateString();
            $jobs = TodoList::withoutPo(WorkJob::query()->whereIn('id', $finds->pluck('work_job_id')->unique()->all())->whereDate('ends_on', '>=', $since)->get());
            $status = PoStatus::forJobs($jobs);
            $noPo = $jobs->filter(fn (WorkJob $j) => ($status[$j->id]['invoice'] ?? null) === null)->pluck('id')->flip();
            $docs = Document::query()->whereIn('id', $finds->pluck('ref')->filter(fn ($r) => ctype_digit((string) $r))->map(fn ($r) => (int) $r)->all())->get(['id', 'parent_id'])->keyBy('id');
            $tops = Document::query()->whereIn('id', $docs->map(fn (Document $d) => $d->parent_id ?? $d->id)->unique()->values()->all())->with('children')->get()->keyBy('id');
            foreach ($finds as $f) {
                $key = 'no_po:'.$f->work_job_id;
                $doc = $docs[(int) $f->ref] ?? null;
                $top = $doc !== null ? ($tops[$doc->parent_id ?? $doc->id] ?? null) : null;
                if ($top === null || ! isset($noPo[$f->work_job_id]) || ! $keep($key)
                    || ($top->work_job_id !== null && (int) $top->work_job_id !== (int) $f->work_job_id) || ! self::mayBePo($top)) {
                    continue;
                }
                foreach (GmailMessage::query()->where('document_id', $top->id)->whereNotNull('message_id')->pluck('message_id') as $id) {
                    $put((string) $id, $key);
                    $own[(string) $id] = true;
                }
            }
        }

        // An offer of work to answer, and a booking with no job yet: the newest email Expend kept in its conversations.
        $opps = TodoList::toAnswer(Opportunity::query())->get()->map(fn (Opportunity $o) => [$o, 'opp_reply:'.$o->id.':'.$o->reply_by->format('Y-m-d')])
            ->concat(Opportunity::query()->needsJob()->get()->map(fn (Opportunity $o) => [$o, 'opp_job:'.$o->id]));
        foreach ($opps as [$o, $key]) {
            $threads = Opportunities::gmailThreads($o);
            if ($threads === [] || ! $keep($key)) {
                continue;
            }
            $newest = GmailMessage::query()->whereIn('thread_id', $threads)->where('status', 'stored')->orderByDesc('sent_at')->orderByDesc('id')->value('message_id');
            if ($newest) {
                $put((string) $newest, $key);
            }
        }

        if ($want === []) {
            return [];
        }
        // Every email Expend kept later in the same conversation is wanted too, for the same items: so a new message in a
        // tracked conversation (kept by the check as needs_you) gets the label. Not the older ones (a booking
        // conversation can go back years), and not for a possible PO (a reply to it isn't the PO).
        $kept = GmailMessage::query()->whereIn('message_id', array_keys($want))->thisAccount()->whereNotNull('thread_id')->get(['message_id', 'thread_id', 'sent_at', 'created_at']);
        $byThread = [];
        foreach ($kept as $m) {
            $keys = array_values(array_filter($want[(string) $m->message_id], fn (string $k) => ! (isset($own[(string) $m->message_id]) && str_starts_with($k, 'no_po:'))));
            if ($keys === []) {
                continue;
            }
            $thread = (string) $m->thread_id;
            $at = ($m->sent_at ?? $m->created_at)?->getTimestamp() ?? 0;
            $byThread[$thread] = ['keys' => array_values(array_unique([...($byThread[$thread]['keys'] ?? []), ...$keys])), 'from' => min($byThread[$thread]['from'] ?? PHP_INT_MAX, $at)];
        }
        if ($byThread !== []) {
            foreach (GmailMessage::query()->whereIn('thread_id', array_keys($byThread))->where('status', 'stored')->thisAccount()->get(['message_id', 'thread_id', 'sent_at', 'created_at']) as $row) {
                $thread = $byThread[(string) $row->thread_id];
                if ((($row->sent_at ?? $row->created_at)?->getTimestamp() ?? 0) < $thread['from']) {
                    continue;
                }
                foreach ($thread['keys'] as $key) {
                    $put((string) $row->message_id, $key);
                }
            }
        }

        // Only what Expend kept, from the Google account it reads now (an email kept from the one connected before has an
        // id that means nothing in this one).
        $known = GmailMessage::query()->whereIn('message_id', array_keys($want))->thisAccount()->pluck('message_id')->map(fn ($id) => (string) $id)->flip();

        return array_filter($want, fn ($keys, $id) => isset($known[(string) $id]), ARRAY_FILTER_USE_BOTH);
    }

    /** Whether a kept email may be a PO: it, or a file in it, was read as one, or its subject or a file's name has PO words. */
    private static function mayBePo(Document $email): bool
    {
        $family = collect([$email])->merge($email->children);

        return $family->contains(fn (Document $d) => PoStatus::isPo($d))
            || MailSieve::poWords(implode("\n", [(string) $email->email_subject, ...$family->pluck('original_name')->filter()->all()]));
    }

    /**
     * Make Gmail match the to-do list: the label on what wants it, off what no longer does. Switched off (or read only,
     * or Gmail turning Expend away): the label is taken off what Expend put it on, once, when it can be.
     *
     * @return array{added:int, removed:int}
     */
    public function sync(): array
    {
        $this->adoptAfterRollback();
        $labelled = GmailFlag::query()->whereNotNull('labelled_at')->whereNull('unlabelled_at')->get()->keyBy('message_id');
        if (! self::enabled()) {
            if ($labelled->isEmpty() || ! GmailClient::canModify() || InvoiceEmails::cantSee() !== null) {
                return ['added' => 0, 'removed' => 0];
            }
            $id = $this->existingLabelId();
            $removed = $id !== null ? $this->change(array_keys($labelled->all()), [], [$id]) : ['done' => array_keys($labelled->all()), 'gone' => []];
            if ($removed === null) {
                return ['added' => 0, 'removed' => 0]; // you deleted it in Gmail: off already
            }
            GmailFlag::query()->whereIn('message_id', array_keys($labelled->all()))->update(['unlabelled_at' => now()]);
            $this->audit('gmail.needs_you_removed', array_keys($labelled->all()), []);

            return ['added' => 0, 'removed' => $labelled->count()];
        }

        $wanted = self::wanted();
        // A message Gmail no longer has is never asked for again (labelled_at empty, unlabelled_at set).
        $gone = GmailFlag::query()->whereNull('labelled_at')->whereNotNull('unlabelled_at')->pluck('message_id')->map(fn ($id) => (string) $id)->flip();
        $add = array_values(array_filter(array_keys($wanted), fn ($id) => ! $labelled->has($id) && ! isset($gone[(string) $id])));
        $remove = array_values(array_filter(array_keys($labelled->all()), fn ($id) => ! isset($wanted[$id])));

        // Which to-do items want a message still labelled, kept up to date.
        foreach ($labelled as $id => $flag) {
            if (isset($wanted[$id]) && ($flag->todo_keys ?? []) !== $wanted[$id]) {
                $flag->update(['todo_keys' => $wanted[$id]]);
            }
        }
        if ($add === [] && $remove === []) {
            return ['added' => 0, 'removed' => 0];
        }

        $labelId = $this->labelId();
        if ($labelId === null) {
            return ['added' => 0, 'removed' => 0]; // you deleted it in Gmail: switched off
        }
        $added = $removedIds = [];
        if ($add !== []) {
            $result = $this->change($add, [$labelId], []);
            if ($result === null) {
                return ['added' => 0, 'removed' => 0];
            }
            $threads = GmailMessage::query()->whereIn('message_id', $add)->pluck('thread_id', 'message_id');
            foreach ($result['done'] as $id) {
                GmailFlag::query()->updateOrCreate(['message_id' => $id], ['thread_id' => $threads[$id] ?? null, 'todo_keys' => $wanted[$id], 'labelled_at' => now(), 'unlabelled_at' => null]);
                $added[] = $id;
            }
            foreach ($result['gone'] as $id) {
                GmailFlag::query()->updateOrCreate(['message_id' => $id], ['thread_id' => $threads[$id] ?? null, 'todo_keys' => $wanted[$id], 'labelled_at' => null, 'unlabelled_at' => now()]);
            }
        }
        if ($remove !== []) {
            $result = $this->change($remove, [], [$labelId]);
            if ($result === null) {
                return ['added' => count($added), 'removed' => 0];
            }
            // Gone from Gmail or taken off: either way it no longer has the label.
            GmailFlag::query()->whereIn('message_id', $remove)->update(['unlabelled_at' => now()]);
            $removedIds = $result['done'];
        }
        if ($added !== []) {
            $this->audit('gmail.needs_you_added', $added, $wanted);
        }
        if ($removedIds !== []) {
            $this->audit('gmail.needs_you_removed', $removedIds, []);
        }
        Setting::put('gmail_needs_you_status', ['at' => now()->toIso8601String(), 'ok' => true, 'message' => null, 'deleted_by_you' => false]);

        return ['added' => count($added), 'removed' => count($removedIds)];
    }

    /**
     * After a rollback, gmail_flags comes back empty while Gmail still shows the label on the emails Expend put it on:
     * with no record at all and the label's id kept, the emails carrying it in Gmail are taken as labelled by Expend
     * (for no item), so sync() takes it off those no longer wanted. Only Expend puts this label on. The id kept is used
     * while the account connected now is the one it was kept for (gmail_needs_you_label_account) and still has it,
     * whatever it's called now (you may have renamed it); else the label is found by Expend's own name: the older release
     * may have connected another account (whose own label can have that id). With neither (you deleted the label while
     * rolled back, as the README says) the id is forgotten, so the label is found or made again by its name when it's
     * next wanted (never taken as "you deleted it": that's only while Expend keeps its record).
     */
    private function adoptAfterRollback(): void
    {
        $stored = Setting::get('gmail_needs_you_label_id');
        if (! $stored || GmailFlag::query()->exists() || ! GmailClient::canModify() || InvoiceEmails::cantSee() !== null) {
            return;
        }
        $page = null;
        $found = [];
        try {
            $labels = collect(GmailClient::labels());
            // The id kept, when the account connected now is the one it was kept for and still has it (you may have
            // renamed it); else the label by Expend's name.
            $same = GmailClient::account() !== null && Setting::get(self::ACCOUNT_SETTING) === GmailClient::account();
            $label = ($same ? $labels->first(fn ($l) => (string) ($l['id'] ?? '') === (string) $stored) : null)
                ?? $labels->first(fn ($l) => mb_strtolower((string) ($l['name'] ?? '')) === mb_strtolower(self::LABEL));
            $this->keepId($label !== null ? (string) $label['id'] : null);
            if ($label === null) {
                return;
            }
            $labelId = (string) $label['id'];
            for ($i = 0; $i < 10; $i++) {
                $data = GmailClient::get('messages', array_filter(['labelIds' => (string) $labelId, 'maxResults' => 500, 'pageToken' => $page]));
                foreach ($data['messages'] ?? [] as $m) {
                    $found[(string) $m['id']] = $m['threadId'] ?? null;
                }
                if (! ($page = $data['nextPageToken'] ?? null)) {
                    break;
                }
            }
        } catch (Throwable) {
            return; // tried again at the next sync
        }
        foreach ($found as $id => $thread) {
            GmailFlag::query()->firstOrCreate(['message_id' => $id], ['thread_id' => $thread, 'todo_keys' => [], 'labelled_at' => now(), 'unlabelled_at' => null]);
        }
    }

    /**
     * Add or take off the label: the ids done, and those Gmail no longer has. Null when the label is gone (you deleted
     * it in Gmail): then the label is switched off.
     *
     * @param  list<string>  $ids
     * @return array{done: list<string>, gone: list<string>}|null
     */
    private function change(array $ids, array $add, array $remove): ?array
    {
        try {
            GmailClient::modifyMessages($ids, $add, $remove);

            return ['done' => $ids, 'gone' => []];
        } catch (GoogleError $e) {
            if (self::labelMissing($e)) {
                $this->deletedByYou();

                return null;
            }
            if (! self::idMissing($e)) {
                throw $e;
            }
        }
        // One of them isn't in Gmail any more (deleted): each on its own, so the rest still change.
        $done = $gone = [];
        foreach ($ids as $id) {
            try {
                GmailClient::modifyMessages([$id], $add, $remove);
                $done[] = $id;
            } catch (GoogleError $e) {
                if (self::labelMissing($e)) {
                    $this->deletedByYou();

                    return null;
                }
                if (! self::idMissing($e)) {
                    throw $e;
                }
                $gone[] = $id;
            }
        }

        return ['done' => $done, 'gone' => $gone];
    }

    /** The label's id: the one kept, else found by its name, else made (and audited). Null when you deleted it. */
    private function labelId(): ?string
    {
        $stored = Setting::get('gmail_needs_you_label_id');
        $labels = GmailClient::labels();
        if ($stored) {
            if (collect($labels)->contains(fn ($l) => (string) ($l['id'] ?? '') === (string) $stored)) {
                return (string) $stored;
            }
            $this->deletedByYou();

            return null;
        }
        $found = collect($labels)->first(fn ($l) => mb_strtolower((string) ($l['name'] ?? '')) === mb_strtolower(self::LABEL));
        if ($found !== null) {
            $this->keepId((string) $found['id']);

            return (string) $found['id'];
        }
        $made = GmailClient::createLabel(['name' => self::LABEL, 'labelListVisibility' => 'labelShow', 'messageListVisibility' => 'show', 'color' => self::COLOUR]);
        $this->keepId((string) $made['id']);
        AuditLog::record('gmail.label_created', 'Settings', null, ['name' => self::LABEL], null, 'system');

        return (string) $made['id'];
    }

    /** Keep the label's id, and the Google account it's in (an id means nothing in another account). */
    private function keepId(?string $id): void
    {
        Setting::put('gmail_needs_you_label_id', $id);
        Setting::put(self::ACCOUNT_SETTING, $id !== null ? GmailClient::account() : null);
    }

    /** The label's id when it's there already (never made): for taking it off. */
    private function existingLabelId(): ?string
    {
        $stored = Setting::get('gmail_needs_you_label_id');
        if ($stored) {
            return (string) $stored;
        }
        $found = collect(GmailClient::labels())->first(fn ($l) => mb_strtolower((string) ($l['name'] ?? '')) === mb_strtolower(self::LABEL));

        return $found !== null ? (string) $found['id'] : null;
    }

    /** You deleted the label in Gmail: Expend stops using it until you turn it back on in Settings. */
    private function deletedByYou(): void
    {
        Setting::put('gmail_label_needs_you', false);
        $this->keepId(null);
        $at = now();
        GmailFlag::query()->whereNull('unlabelled_at')->update(['unlabelled_at' => $at]);
        Setting::put('gmail_needs_you_status', ['at' => $at->toIso8601String(), 'ok' => false, 'message' => self::DELETED, 'deleted_by_you' => true]);
        AuditLog::record('gmail.needs_you_off', 'Settings', null, ['label' => self::LABEL], self::DELETED, 'system');
    }

    /** @param  list<string>  $ids  @param  array<string, list<string>>  $keys */
    private function audit(string $event, array $ids, array $keys): void
    {
        $allKeys = array_values(array_unique(array_merge(...array_values(array_intersect_key($keys, array_flip($ids))) ?: [[]])));
        AuditLog::record($event, 'Settings', null, ['count' => count($ids), 'messages' => array_slice($ids, 0, 50), 'keys' => array_slice($allKeys, 0, 20)], null, 'system');
    }

    private static function labelMissing(GoogleError $e): bool
    {
        return $e->status === 400 && preg_match('/invalid label|label.*not.*found|labelId not found/i', $e->getMessage()) === 1;
    }

    private static function idMissing(GoogleError $e): bool
    {
        return $e->status === 404 || ($e->status === 400 && preg_match('/invalid id|not\s*found/i', $e->getMessage()) === 1);
    }
}
