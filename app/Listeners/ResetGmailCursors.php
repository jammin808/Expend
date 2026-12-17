<?php

namespace App\Listeners;

use App\Domain\Gmail\GmailChangeCheck;
use App\Domain\Invoices\InvoiceEmails;
use App\Domain\Jobs\PoRequests;
use App\Events\GoogleAccountChanged;
use App\Models\GmailFlag;
use App\Models\GmailMessage;
use App\Models\InvoiceEmail;
use App\Models\PoRequest;
use App\Models\Setting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * A different Google account: the hourly check starts again from the last 14 days, its waiting list is emptied, the
 * label ids are found again by name, every "Expend/Needs you" label Expend put on counts as off (it's in the other
 * account), and the emails kept so far are marked as the old account's (gmail_messages.account), so none of their ids
 * is sent to the new account (the label) or linked to from it (Open in Gmail).
 *
 * The drafts Expend made in the old account are closed, not called sent or deleted: an invoice or reminder draft as
 * elsewhere, a PO request as old_account. Expend can't see them from the new account, so the invoice can be put in
 * Gmail again (or marked as sent by you) and the job's PO asked for again. Which account they're in is remembered
 * (gmail_drafts_elsewhere). Connecting that account again looks at every one of them: the newest draft of an invoice
 * (or of its reminder) is opened again when the invoice still wants it and nothing is open for it in this account, so
 * the next check sees whether it was sent from there meanwhile (and a second draft isn't made beside it); a newer one
 * in the other account stays elsewhere, and so does a reminder once a newer reminder went. The rest (the invoice sent
 * another way, or voided, an older draft, a reminder overtaken) are listed under that account for the invoice check to
 * take out while it's connected and they're still as Expend made them (InvoiceEmails::BACK_SETTING; audited there): a
 * check of another account never touches them, and they wait for that account. A PO request is opened again when the
 * job has no other request open. Nothing kept is deleted here, and nothing is said in the audit log (no draft changed).
 */
final class ResetGmailCursors
{
    public const WHY = 'In the drafts of the Google account connected before';

    public function handle(GoogleAccountChanged $event): void
    {
        Setting::put('gmail_history_id', null);
        Cache::forget(GmailChangeCheck::FALLBACK_KEY);
        Setting::put('gmail_check_backlog', []);
        Setting::put('gmail_needs_you_label_id', null);
        Setting::put('gmail_needs_you_label_account', null);
        Setting::put('gmail_label_id', null);
        GmailFlag::query()->whereNotNull('labelled_at')->whereNull('unlabelled_at')->update(['unlabelled_at' => now()]);

        $old = mb_strtolower(trim($event->old));
        $new = mb_strtolower(trim($event->new));
        if ($old !== '') {
            GmailMessage::query()->whereNull('account')->update(['account' => $old]);
        }
        DB::transaction(function () use ($old, $new) {
            $away = (array) Setting::get('gmail_drafts_elsewhere');

            // The old account's drafts: closed, and remembered under it.
            $invoiceEmails = InvoiceEmail::query()->where('route', 'gmail')->where('status', 'drafted')->pluck('id')->map(fn ($id) => (int) $id)->all();
            InvoiceEmail::query()->whereIn('id', $invoiceEmails)->update(['status' => 'elsewhere', 'checked_at' => now(), 'error' => self::WHY]);
            $poRequests = PoRequest::query()->whereIn('status', PoRequests::OPEN)->pluck('id')->map(fn ($id) => (int) $id)->all();
            PoRequest::query()->whereIn('id', $poRequests)->update(['status' => 'old_account', 'checked_at' => now(), 'error' => self::WHY]);
            if ($old !== '' && ($invoiceEmails !== [] || $poRequests !== [])) {
                $was = (array) ($away[$old] ?? []);
                $away[$old] = [
                    'invoice_emails' => array_values(array_unique([...array_map('intval', (array) ($was['invoice_emails'] ?? [])), ...$invoiceEmails])),
                    'po_requests' => array_values(array_unique([...array_map('intval', (array) ($was['po_requests'] ?? [])), ...$poRequests])),
                ];
            }

            // The new account's own drafts, closed when you left it: every one is looked at again.
            if ($new !== '' && isset($away[$new])) {
                $back = (array) $away[$new];
                unset($away[$new]);
                $backs = (array) Setting::get(InvoiceEmails::BACK_SETTING);
                $takeOut = array_map('intval', (array) ($backs[$new] ?? []));
                $seen = [];
                $rows = InvoiceEmail::query()->whereIn('id', (array) ($back['invoice_emails'] ?? []))->where('status', 'elsewhere')->with('invoice')->orderByDesc('id')->get();
                foreach ($rows as $row) {
                    $newest = ! isset($seen[$row->invoice_id.':'.$row->kind]);
                    $seen[$row->invoice_id.':'.$row->kind] = true;
                    if ($row->gmail_draft_id === null) {
                        continue;
                    }
                    $invoice = $row->invoice;
                    // A reminder isn't wanted once a newer one went (from the other account, or by email).
                    $wanted = $newest && $invoice !== null && $invoice->status === 'issued' && ($row->kind !== 'invoice' || $invoice->sent_at === null)
                        && ($row->kind !== 'reminder' || ! InvoiceEmails::remindedSince($invoice, $row))
                        && InvoiceEmails::open($invoice, $row->kind) === null;
                    if ($wanted) {
                        $row->forceFill(['status' => 'drafted', 'error' => null, 'checked_at' => now()])->save();
                    } else {
                        $takeOut[] = (int) $row->id;
                    }
                }
                $backs[$new] = array_values(array_unique($takeOut));
                Setting::put(InvoiceEmails::BACK_SETTING, array_filter($backs));
                foreach (PoRequest::query()->whereIn('id', (array) ($back['po_requests'] ?? []))->where('status', 'old_account')->orderBy('id')->get() as $row) {
                    if ($row->gmail_draft_id !== null && PoRequests::open((int) $row->work_job_id) === null) {
                        $row->forceFill(['status' => 'drafted', 'error' => null, 'checked_at' => now()])->save();
                    }
                }
            }

            Setting::put('gmail_drafts_elsewhere', $away);
        });
    }
}
