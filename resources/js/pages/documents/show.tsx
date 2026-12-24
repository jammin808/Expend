import { CheckBadge, type Check } from '@/components/check-badge';
import { askFirst } from '@/components/confirm-sheet';
import { DocLine, InvoicedTick, type DocRow } from '@/components/doc-line';
import { Money } from '@/components/money';
import { NativeSelect } from '@/components/native-select';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/app-layout';
import { day, money } from '@/lib/format';
import { cn } from '@/lib/utils';
import { needsWords, statementPeriod, type DocumentStatement } from '@/types/statements';
import { Head, Link, router, useForm } from '@inertiajs/react';
import { AlertTriangle, CheckCircle2, Download, Sparkles, Trash2 } from 'lucide-react';

interface Fact {
    id: number;
    field: string;
    label: string;
    value: string;
    on_date: string | null;
    at_time: string | null;
    quote: string;
    page: number | null;
    verified: boolean;
    verification_note: string | null;
}

interface PoLine {
    description: string;
    quantity: number;
    unit_price_minor: number;
    amount_minor: number;
    quote: string;
    verified: boolean;
    note: string | null;
}

interface Props {
    document: DocRow & {
        text: string | null;
        text_status: string;
        error: string | null;
        invite: boolean;
        check: Check | null;
        linked_by: string | null;
        link_hint: null | { job_id: number; title: string; reason: string | null; note: string };
        extraction: null | {
            summary: string;
            job_link_reason: string | null;
            new_job: null | {
                title: string;
                client: string | null;
                starts_on: string | null;
                ends_on: string | null;
                venue: string | null;
                postcode: string | null;
                verified: boolean;
            };
            po: null | {
                po_number: string | null;
                bill_to_name: string | null;
                currency: string;
                lines: PoLine[];
                stated_total_minor: number | null;
                lines_total_minor: number;
                lines_match_total: boolean | null;
                total_verified: boolean;
            };
            receipt: null | { merchant: string | null; date: string | null; amount_minor: number; currency: string; verified: boolean };
            unverified_count: number;
        };
        facts: Fact[];
        children: DocRow[];
        parent: DocRow | null;
        invoices: { id: number; number: string | null; status: string; total_minor: number }[];
    };
    jobs: { id: number; title: string; starts_on: string }[];
    kinds: Record<string, string>;
    aiReady: boolean;
    /** Set when it's a bank or card statement: how its read stands, and the import made from it. */
    statement: DocumentStatement | null;
}

/** A bank or card statement: import its lines (on the statement's own page), or what was imported from it. */
function StatementCard({ id, s }: { id: number; s: DocumentStatement }) {
    const period = statementPeriod(s.period);
    const done = s.batch && (s.batch.status === 'committed' || s.batch.status === 'quarantined');
    const card = s.kind === 'credit_card';
    return (
        <div className="flex flex-wrap items-center justify-between gap-3 rounded-xl border p-4 text-sm">
            <span className="min-w-0">
                <strong>
                    {card ? 'Card statement' : 'Bank statement'}
                    {period ? `, ${period}` : ''}.
                </strong>{' '}
                {done && s.batch
                    ? s.batch.status === 'quarantined'
                        ? `Held for checking in ${s.batch.account} on ${day(s.batch.at)}. Accept it or discard it on the Imports page.`
                        : `Imported into ${s.batch.account} on ${day(s.batch.at)} (${s.batch.imported} ${s.batch.imported === 1 ? 'line' : 'lines'}). Undo it on the Imports page.`
                    : s.covered
                      ? `Already in Expend: you marked it done on ${day(s.covered.at)}${s.covered.account ? `, checked against ${s.covered.account}` : ''}.`
                      : `${s.lines ? `${s.lines} ${s.lines === 1 ? 'line' : 'lines'} read. ` : ''}${needsWords[s.needs]}.`}
            </span>
            {done ? (
                <Button variant="outline" className="h-10" asChild>
                    <Link href="/imports">Go to Imports</Link>
                </Button>
            ) : (
                <Button className="h-10" variant={s.covered ? 'outline' : 'default'} asChild>
                    <Link href={`/imports/statements/${id}`}>
                        {s.covered ? 'Open the statement' : card ? 'Import as card lines' : 'Import as bank lines'}
                    </Link>
                </Button>
            )}
        </div>
    );
}

function Verified({ ok, note }: { ok: boolean; note?: string | null }) {
    return ok ? (
        <span className="inline-flex items-center gap-1 text-xs text-emerald-700" title="The quoted words were found in the document">
            <CheckCircle2 className="size-3.5" /> verified
        </span>
    ) : (
        <span className="inline-flex items-center gap-1 text-xs text-amber-700" title={note ?? ''}>
            <AlertTriangle className="size-3.5" /> check
        </span>
    );
}

export default function DocumentShow({ document: d, jobs, kinds, aiReady, statement }: Props) {
    const x = d.extraction;
    const newJob = useForm({
        title: x?.new_job?.title ?? '',
        client: x?.new_job?.client ?? '',
        starts_on: x?.new_job?.starts_on ?? '',
        ends_on: x?.new_job?.ends_on ?? x?.new_job?.starts_on ?? '',
        location: x?.new_job?.venue ?? '',
        postcode: x?.new_job?.postcode ?? '',
    });

    return (
        <AppLayout
            breadcrumbs={[
                { title: 'Documents', href: '/documents' },
                { title: d.subject ?? d.name, href: `/documents/${d.id}` },
            ]}
        >
            <Head title={d.name} />
            <div className="mx-auto w-full max-w-5xl space-y-5 p-4 md:p-6">
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <div className="min-w-0">
                        <h1 className="flex flex-wrap items-center gap-2 text-xl font-semibold tracking-tight break-words">
                            {/* A long file name with no spaces wraps anywhere, rather than widening the page. */}
                            <span className="min-w-0 [overflow-wrap:anywhere]">{d.subject ?? d.name}</span>
                            {d.invoiced && <InvoicedTick invoiced={d.invoiced} />}
                        </h1>
                        <p className="text-muted-foreground text-sm">
                            {kinds[d.kind]} · {d.received} · via {d.source}
                            {d.from ? ` · from ${d.from}` : ''}
                        </p>
                        {d.extraction && <CheckBadge full check={d.check} subject={{ type: 'document', id: d.id }} className="mt-1" />}
                        {d.parent && (
                            <p className="text-sm">
                                Attachment of{' '}
                                <Link href={`/documents/${d.parent.id}`} className="underline">
                                    {d.parent.subject ?? d.parent.name}
                                </Link>
                            </p>
                        )}
                    </div>
                    <div className="flex flex-wrap gap-2">
                        <Button variant="outline" asChild>
                            <a href={`/documents/${d.id}/file`}>
                                <Download /> Original
                            </a>
                        </Button>
                        {d.status !== 'held' && d.kind !== 'email' && !d.invite && (
                            <Button
                                disabled={!aiReady}
                                onClick={() => router.post(`/documents/${d.id}/read`, {}, { preserveScroll: true })}
                                title={aiReady ? '' : 'Add a Claude API key in Settings › Integrations'}
                            >
                                <Sparkles /> {d.status === 'extracted' ? 'Read again' : 'Read with AI'}
                            </Button>
                        )}
                        <Button
                            variant="ghost"
                            size="icon"
                            aria-label="Delete"
                            onClick={() =>
                                askFirst({
                                    title: 'Delete this document?',
                                    description:
                                        d.children.length > 0
                                            ? `“${d.subject ?? d.name}” and its ${d.children.length === 1 ? 'attachment' : `${d.children.length} attachments`} are deleted. This can’t be undone.`
                                            : `“${d.subject ?? d.name}” is deleted. This can’t be undone.`,
                                    confirm: 'Delete',
                                    destructive: true,
                                    send: (_, on) => router.delete(`/documents/${d.id}`, { ...on }),
                                })
                            }
                        >
                            <Trash2 />
                        </Button>
                    </div>
                </div>

                {statement && <StatementCard id={d.id} s={statement} />}

                {d.status === 'held' && (
                    <div className="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-amber-300 bg-amber-50 p-4 text-sm dark:bg-amber-950/30">
                        <span>
                            <strong>Held for your approval.</strong> {d.held_reason}
                        </span>
                        <Button size="sm" onClick={() => router.patch(`/documents/${d.id}`, { approve: true }, { preserveScroll: true })}>
                            Approve
                        </Button>
                    </div>
                )}
                {d.error && d.status === 'failed' && (
                    <p className="rounded-lg bg-rose-50 p-3 text-sm text-rose-900 dark:bg-rose-950/30 dark:text-rose-200">{d.error}</p>
                )}
                {d.status === 'skipped' && (
                    <p className="bg-muted text-muted-foreground rounded-lg p-3 text-sm">
                        <strong className="text-foreground">No AI read needed.</strong> {d.error ?? ''}
                        {d.kind !== 'email' && !d.invite && ' You can still press Read with AI.'}
                    </p>
                )}
                {d.status === 'waiting_budget' && (
                    <p className="rounded-lg bg-amber-50 p-3 text-sm text-amber-900 dark:bg-amber-950/30 dark:text-amber-200">
                        <strong>Waiting for AI budget.</strong> There wasn’t room in this month’s AI budget to read it. Expend reads it on its own
                        overnight once there’s room, or press Read with AI.
                    </p>
                )}

                <div className="grid gap-3 rounded-xl border p-4 sm:grid-cols-2">
                    <label className="space-y-1 text-sm">
                        <span className="text-muted-foreground">Job</span>
                        <NativeSelect
                            value={d.job?.id ?? ''}
                            onChange={(e) =>
                                router.patch(
                                    `/documents/${d.id}`,
                                    { work_job_id: e.target.value ? Number(e.target.value) : null },
                                    { preserveScroll: true },
                                )
                            }
                        >
                            <option value="">Not linked to a job</option>
                            {jobs.map((j) => (
                                <option key={j.id} value={j.id}>
                                    {j.title} · {j.starts_on}
                                </option>
                            ))}
                        </NativeSelect>
                        {x?.job_link_reason && d.job && d.linked_by === 'ai' && (
                            <span className="text-muted-foreground text-xs">Linked by AI (checked against the document): {x.job_link_reason}</span>
                        )}
                        {d.link_hint && (
                            <span className="block rounded-md border border-amber-300 p-2 text-xs dark:border-amber-800">
                                AI thinks this is for <strong>{d.link_hint.title}</strong>
                                {d.link_hint.reason ? ` (${d.link_hint.reason})` : ''}. {d.link_hint.note}{' '}
                                <button
                                    type="button"
                                    className="underline underline-offset-2"
                                    onClick={() => router.patch(`/documents/${d.id}`, { work_job_id: d.link_hint!.job_id }, { preserveScroll: true })}
                                >
                                    Link it
                                </button>
                            </span>
                        )}
                    </label>
                    <label className="space-y-1 text-sm">
                        <span className="text-muted-foreground">Kind</span>
                        <NativeSelect
                            value={d.kind}
                            onChange={(e) => router.patch(`/documents/${d.id}`, { kind: e.target.value }, { preserveScroll: true })}
                        >
                            {Object.entries(kinds).map(([k, v]) => (
                                <option key={k} value={k}>
                                    {v}
                                </option>
                            ))}
                        </NativeSelect>
                    </label>
                </div>

                {x?.summary && <p className="text-base">{x.summary}</p>}

                {x?.new_job && !d.job && (
                    <form
                        className="space-y-3 rounded-xl border border-sky-300 p-4"
                        onSubmit={(e) => {
                            e.preventDefault();
                            // Kept in place when it's refused, so the reasons below are in view.
                            newJob.post(`/documents/${d.id}/job`, { preserveScroll: 'errors' });
                        }}
                    >
                        <p className="font-medium">This looks like a new job. Check the details, then create it.</p>
                        <div className="grid gap-2 sm:grid-cols-3">
                            <Input
                                value={newJob.data.title}
                                onChange={(e) => newJob.setData('title', e.target.value)}
                                placeholder="Job"
                                aria-label="Job"
                                aria-invalid={!!newJob.errors.title}
                            />
                            <Input
                                value={newJob.data.client}
                                onChange={(e) => newJob.setData('client', e.target.value)}
                                placeholder="Client"
                                aria-label="Client"
                                aria-invalid={!!newJob.errors.client}
                            />
                            <Input
                                value={newJob.data.location}
                                onChange={(e) => newJob.setData('location', e.target.value)}
                                placeholder="Venue"
                                aria-label="Venue"
                                aria-invalid={!!newJob.errors.location}
                            />
                            <Input
                                type="date"
                                value={newJob.data.starts_on}
                                onChange={(e) => newJob.setData('starts_on', e.target.value)}
                                aria-label="Starts"
                                aria-invalid={!!newJob.errors.starts_on}
                            />
                            <Input
                                type="date"
                                value={newJob.data.ends_on}
                                onChange={(e) => newJob.setData('ends_on', e.target.value)}
                                aria-label="Ends"
                                aria-invalid={!!newJob.errors.ends_on}
                            />
                            <Input
                                value={newJob.data.postcode}
                                onChange={(e) => newJob.setData('postcode', e.target.value)}
                                placeholder="Postcode"
                                aria-label="Postcode"
                                aria-invalid={!!newJob.errors.postcode}
                            />
                        </div>
                        {Object.entries(newJob.errors).map(([k, e]) => (
                            <p key={k} className="text-sm text-rose-600">
                                {e}
                            </p>
                        ))}
                        <Button size="sm" disabled={newJob.processing}>
                            Create job and link
                        </Button>
                    </form>
                )}

                {d.facts.length > 0 && (
                    <section className="space-y-2">
                        <h2 className="font-semibold">Details found</h2>
                        <ul className="divide-y rounded-xl border text-sm">
                            {d.facts.map((f) => (
                                <li
                                    key={f.id}
                                    className={cn(
                                        'grid gap-1 p-3 sm:grid-cols-[10rem_1fr_auto]',
                                        !f.verified && 'bg-amber-50/50 dark:bg-amber-950/20',
                                    )}
                                >
                                    <span className="text-muted-foreground">{f.label}</span>
                                    <span>
                                        <span className="font-medium">{f.value}</span>
                                        {(f.on_date || f.at_time) && (
                                            <span className="text-muted-foreground">
                                                {' '}
                                                · {f.on_date} {f.at_time}
                                            </span>
                                        )}
                                        <span className="text-muted-foreground block text-xs italic">
                                            “{f.quote}”{f.page ? ` (page ${f.page})` : ''}
                                        </span>
                                    </span>
                                    <Verified ok={f.verified} note={f.verification_note} />
                                </li>
                            ))}
                        </ul>
                    </section>
                )}

                {x?.po && (
                    <section className="space-y-2">
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <h2 className="font-semibold">
                                Purchase order {x.po.po_number}
                                {x.po.bill_to_name ? ` · ${x.po.bill_to_name}` : ''}
                            </h2>
                            <Button size="sm" onClick={() => router.post(`/documents/${d.id}/invoice`)}>
                                Draft invoice from this PO
                            </Button>
                        </div>
                        <table className="w-full rounded-xl border text-sm">
                            <tbody className="divide-y">
                                {x.po.lines.map((l, i) => (
                                    <tr key={i}>
                                        <td className="p-2">
                                            {l.description}
                                            <span className="text-muted-foreground block text-xs italic">“{l.quote}”</span>
                                        </td>
                                        <td className="p-2 text-right tabular-nums">
                                            {l.quantity} × {money(l.unit_price_minor, x.po!.currency)}
                                        </td>
                                        <td className="p-2 text-right font-medium tabular-nums">{money(l.amount_minor, x.po!.currency)}</td>
                                        <td className="p-2">
                                            <Verified ok={l.verified} note={l.note} />
                                        </td>
                                    </tr>
                                ))}
                                <tr className="font-semibold">
                                    <td className="p-2">Lines total</td>
                                    <td />
                                    <td className="p-2 text-right tabular-nums">{money(x.po.lines_total_minor, x.po.currency)}</td>
                                    <td className="p-2 text-xs">
                                        {x.po.lines_match_total === true && <span className="text-emerald-700">matches the PO total</span>}
                                        {x.po.lines_match_total === false && (
                                            <span className="text-rose-600">PO says {money(x.po.stated_total_minor, x.po.currency)}</span>
                                        )}
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </section>
                )}

                {x?.receipt && (
                    <p className="text-sm">
                        Receipt: {x.receipt.merchant} · {x.receipt.date} · <Money pence={-x.receipt.amount_minor} currency={x.receipt.currency} />{' '}
                        <Verified ok={x.receipt.verified} />
                    </p>
                )}

                {d.invoices.length > 0 && (
                    <p className="text-sm">
                        Invoices from this document:{' '}
                        {d.invoices.map((i) => (
                            <Link key={i.id} href={`/invoices/${i.id}`} className="mr-2 underline">
                                {i.number ?? 'draft'}
                            </Link>
                        ))}
                    </p>
                )}

                {d.children.length > 0 && (
                    <section className="space-y-2">
                        <h2 className="font-semibold">Attachments</h2>
                        <ul className="divide-y rounded-xl border">
                            {d.children.map((c) => (
                                <li key={c.id}>
                                    <DocLine d={c} kinds={kinds} />
                                </li>
                            ))}
                        </ul>
                    </section>
                )}

                {d.text && (
                    <details className="rounded-xl border p-4 text-sm">
                        <summary className="cursor-pointer font-medium">Text of the document</summary>
                        <pre className="text-muted-foreground mt-3 max-h-[32rem] overflow-auto text-xs whitespace-pre-wrap">{d.text}</pre>
                    </details>
                )}
                {d.text_status === 'image_only' && (
                    <p className="text-muted-foreground text-sm">
                        This is an image or scan, so details read from it can’t be checked word for word. Check them against the original.
                    </p>
                )}
            </div>
        </AppLayout>
    );
}
