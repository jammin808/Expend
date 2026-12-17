import { Button } from '@/components/ui/button';
import { day } from '@/lib/format';
import { Link, router } from '@inertiajs/react';
import { ExternalLink, FileWarning, Mail } from 'lucide-react';
import { useEffect, useState } from 'react';

interface Evidence {
    type: string;
    id: number;
    field?: string;
    quote: string | null;
    verified: boolean;
}

export interface PoChaseItem {
    job_id: number;
    title: string;
    client: string | null;
    starts_on: string;
    ends_on: string;
    why: string;
    days_until: number;
    invoiced: boolean;
    opportunity_id: number | null;
    contact: {
        name: string | null;
        email: string;
        from: 'opportunity' | 'job_document' | 'client' | 'client_email';
        document_id: number | null;
        opportunity_id: number | null;
        verified: boolean;
    } | null;
    evidence: Evidence[];
    dates_text: string;
    request: { to: string; subject: string; body: string; mailto: string } | null;
    /** Expend can put the request in your Gmail drafts (connected, allowed to write drafts, someone to ask), and the last one it did. */
    gmail?: {
        can_draft: boolean;
        request: {
            status: 'pending' | 'drafted' | 'sent' | 'deleted' | 'failed' | 'old_account';
            drafted_at: string | null;
            sent_at: string | null;
            link: string;
        } | null;
    };
}

const fromLabel = {
    opportunity: 'the enquiry it came from',
    job_document: 'the job’s emails',
    client: 'the client’s other work',
    client_email: 'the email on the client',
};

const outline = 'border-input hover:bg-muted inline-flex min-h-11 shrink-0 items-center gap-1.5 rounded-md border px-3 py-1.5 text-sm';

/**
 * Asking for one job's PO: with Gmail, "Put the request in Gmail" (Expend writes a short request as your own Gmail
 * draft, in the enquiry's conversation when there is one; nothing is sent until you send it there), then where it is
 * (in your drafts, asked on 3 Dec, deleted); "Email it yourself" opens your own mail app with the same words. Without
 * Gmail drafts, only the mail-app link, as before.
 */
function AskButtons({ item, busy, onDraft }: { item: PoChaseItem; busy: boolean; onDraft: () => void }) {
    if (!item.request) return null;
    const mailto = (label: string) => (
        <a href={item.request!.mailto} className={outline} title={item.request!.body}>
            <Mail className="size-4" aria-hidden /> {label}
        </a>
    );
    if (!item.gmail?.can_draft) return mailto('Ask for the PO');

    const r = item.gmail.request;
    const openInGmail = r && (
        <a href={r.link} target="_blank" rel="noopener noreferrer" className={outline}>
            <ExternalLink className="size-4" aria-hidden /> Open in Gmail
        </a>
    );
    const put = (
        <Button className="min-h-11" disabled={busy} onClick={onDraft}>
            <Mail className="size-4" aria-hidden /> {busy ? 'Putting it in Gmail…' : 'Put the request in Gmail'}
        </Button>
    );

    if (r?.status === 'drafted' || r?.status === 'pending') {
        return (
            <span className="flex flex-col gap-2 sm:items-end">
                <span className="text-xs">
                    {r.status === 'drafted'
                        ? 'In your Gmail drafts: check it and press Send there.'
                        : 'Being put in your Gmail drafts: look there in a few minutes.'}
                </span>
                {openInGmail}
            </span>
        );
    }
    if (r?.status === 'sent') {
        return (
            <span className="flex flex-col gap-2 sm:items-end">
                <span className="text-xs">You asked on {day(r.sent_at, false)}.</span>
                {openInGmail}
            </span>
        );
    }
    return (
        <span className="flex flex-col gap-2 sm:items-end">
            {r?.status === 'deleted' && <span className="text-xs">The request was deleted from your drafts.</span>}
            <span className="flex flex-wrap gap-2">
                {put}
                {mailto('Email it yourself')}
            </span>
        </span>
    );
}

/**
 * Jobs still waiting for a PO, with who to ask and a short request ready: put in your Gmail drafts by Expend (when it
 * may write drafts), or opened in your own mail app. Nothing is sent from Expend: you send it (or not) yourself.
 */
export function PoChasePanel({ jobId, className, limit, allHref }: { jobId?: number; className?: string; limit?: number; allHref?: string }) {
    const [items, setItems] = useState<PoChaseItem[] | null>(null);
    const [failed, setFailed] = useState(false);
    // Asked again after a request is put in Gmail, so each row says where it is now.
    const [round, setRound] = useState(0);
    const [busy, setBusy] = useState<number | null>(null);
    const draft = (jobIdToAsk: number) => {
        setBusy(jobIdToAsk);
        router.post(
            `/jobs/${jobIdToAsk}/po-request`,
            {},
            {
                preserveScroll: true,
                onFinish: () => {
                    setBusy(null);
                    setRound((n) => n + 1);
                },
            },
        );
    };

    useEffect(() => {
        const ctrl = new AbortController();
        fetch(`/opportunities/po-chase${jobId ? `?job=${jobId}` : ''}`, {
            headers: { Accept: 'application/json' },
            credentials: 'same-origin',
            signal: ctrl.signal,
        })
            .then((r) => (r.ok ? r.json() : Promise.reject(new Error(String(r.status)))))
            .then((d: { items: PoChaseItem[] }) => setItems(d.items))
            .catch((e: Error) => e.name !== 'AbortError' && setFailed(true));
        return () => ctrl.abort();
    }, [jobId, round]);

    if (failed) return null;
    if (items === null || items.length === 0) return null;
    const gmail = items.some((i) => i.gmail?.can_draft);

    return (
        <section
            className={className ?? 'space-y-2 rounded-xl border border-amber-300 bg-amber-50/60 p-4 dark:border-amber-900 dark:bg-amber-950/20'}
            aria-label="No PO yet"
        >
            <div>
                <h2 className="flex items-center gap-2 font-semibold">
                    <FileWarning className="size-4 text-amber-600" aria-hidden /> No PO yet{jobId ? '' : ` (${items.length})`}
                </h2>
                <p className="text-muted-foreground text-xs">
                    {jobId
                        ? gmail
                            ? 'Ask for it before the work, or before you invoice. Expend puts a short request in your Gmail drafts; nothing is sent until you send it.'
                            : 'Ask for it before the work, or before you invoice. The button opens your own email with a short request; nothing is sent until you send it.'
                        : gmail
                          ? 'Jobs starting in the next 60 days, under way, or done and not invoiced. Expend puts a short request in your Gmail drafts; nothing is sent until you send it.'
                          : 'Jobs starting in the next 60 days, under way, or done and not invoiced. Each button opens your own email with a short request; nothing is sent until you send it.'}
                </p>
            </div>
            <ul className="divide-y rounded-lg border bg-white/70 text-sm dark:bg-neutral-950/40">
                {(limit ? items.slice(0, limit) : items).map((i) => (
                    <li key={i.job_id} className="flex flex-col gap-2 p-3 sm:flex-row sm:items-center sm:justify-between">
                        <span className="min-w-0 space-y-0.5">
                            {!jobId && (
                                <Link href={`/jobs/${i.job_id}`} className="block truncate py-2.5 font-medium hover:underline">
                                    {i.title}
                                </Link>
                            )}
                            <span className="text-muted-foreground block text-xs">
                                {i.starts_on === i.ends_on ? day(i.starts_on) : `${day(i.starts_on, false)} – ${day(i.ends_on)}`}
                                {i.client ? ` · ${i.client}` : ''} · {i.why}
                            </span>
                            {i.contact ? (
                                <span className="block text-xs">
                                    Ask {i.contact.name ? `${i.contact.name} ` : ''}
                                    <span className="text-muted-foreground">&lt;{i.contact.email}&gt;</span>
                                    {!i.contact.verified && (
                                        <span className="text-amber-700 dark:text-amber-400">
                                            {' '}
                                            · not found word for word: check it’s the right person
                                        </span>
                                    )}
                                    <span className="text-muted-foreground">
                                        {' '}
                                        · from{' '}
                                        {i.contact.document_id ? (
                                            <Link href={`/documents/${i.contact.document_id}`} className="underline underline-offset-2">
                                                {fromLabel[i.contact.from]}
                                            </Link>
                                        ) : i.contact.opportunity_id ? (
                                            <Link href={`/opportunities/${i.contact.opportunity_id}`} className="underline underline-offset-2">
                                                {fromLabel[i.contact.from]}
                                            </Link>
                                        ) : (
                                            fromLabel[i.contact.from]
                                        )}
                                    </span>
                                </span>
                            ) : (
                                <span className="text-muted-foreground block text-xs">
                                    No one found to ask. Link the PO email to the job, or add the number on the job.
                                </span>
                            )}
                            {i.evidence
                                .filter((e) => e.quote)
                                .slice(0, 1)
                                .map((e) => (
                                    <span key={`${e.type}${e.id}${e.field ?? ''}`} className="text-muted-foreground block text-xs italic">
                                        {e.verified ? '✓' : '⚠'} “{e.quote}”
                                    </span>
                                ))}
                        </span>
                        <AskButtons item={i} busy={busy === i.job_id} onDraft={() => draft(i.job_id)} />
                    </li>
                ))}
            </ul>
            {limit && allHref && items.length > limit && (
                <Link href={allHref} className="inline-flex min-h-11 items-center text-sm underline underline-offset-2">
                    Show all {items.length}
                </Link>
            )}
        </section>
    );
}
