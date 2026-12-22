import { askFirst } from '@/components/confirm-sheet';
import { Money } from '@/components/money';
import { NativeSelect } from '@/components/native-select';
import { toast } from '@/components/toaster';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/app-layout';
import { day, money } from '@/lib/format';
import { cn } from '@/lib/utils';
import { statementPeriod, type StatementLineRow, type StatementPageProps, type StatementPreview } from '@/types/statements';
import { Head, Link, router } from '@inertiajs/react';
import { AlertTriangle, CheckCircle2, FileText, Sparkles } from 'lucide-react';
import { useState, type ReactNode } from 'react';

/** "about 4p", or "about £1.20". */
export function about(pence: number): string {
    return pence < 100 ? `about ${Math.max(1, pence)}p` : `about ${money(pence)}`;
}

const failed = (errors: Record<string, string>) => toast(Object.values(errors)[0] ?? 'That didn’t work. Try again.', 'error');

const methodWords = { text: 'Read from its text', ai: 'Read with AI, every line checked against its text' };

function Box({ tone, children }: { tone: 'ok' | 'warn' | 'bad' | 'plain'; children: ReactNode }) {
    return (
        <div
            className={cn(
                'rounded-xl border p-4 text-sm',
                tone === 'ok' && 'border-emerald-200 bg-emerald-50 dark:border-emerald-900 dark:bg-emerald-950/30',
                tone === 'warn' && 'border-amber-200 bg-amber-50 dark:border-amber-900 dark:bg-amber-950/30',
                tone === 'bad' && 'border-rose-200 bg-rose-50 text-rose-900 dark:border-rose-900 dark:bg-rose-950/30 dark:text-rose-200',
            )}
        >
            {children}
        </div>
    );
}

function Line({ l, tick, onTick }: { l: StatementLineRow; tick?: boolean; onTick?: (v: boolean) => void }) {
    // A line you can tick: the whole row is the tap target, not only the box.
    const Row = onTick ? 'label' : 'div';
    return (
        <li>
            <Row className={cn('flex items-start gap-3 py-2', onTick && 'min-h-11 cursor-pointer')}>
                {onTick && <input type="checkbox" className="mt-1 size-5 shrink-0" checked={tick} onChange={(e) => onTick(e.target.checked)} />}
                <LineText l={l} />
            </Row>
        </li>
    );
}

function LineText({ l }: { l: StatementLineRow }) {
    return (
        <>
            <span className="min-w-0 flex-1">
                <span className="block [overflow-wrap:anywhere]">{l.description}</span>
                <span className="text-muted-foreground block text-xs">
                    {day(l.date)}
                    {l.page ? ` · page ${l.page}` : ''}
                    {l.balance_pence !== null ? ` · balance ${money(l.balance_pence)}` : ''}
                </span>
                {l.match && (
                    <span className="text-muted-foreground block text-xs">
                        {l.state === 'maybe' ? 'Maybe the same as' : 'Same as'} “{l.match.description}”, {day(l.match.date)}, from {l.match.source}
                        {l.match.days ? ` (${l.match.days} ${l.match.days === 1 ? 'day' : 'days'} apart)` : ''}
                    </span>
                )}
                {l.note && <span className="block text-xs text-amber-800 dark:text-amber-300">{l.note}</span>}
            </span>
            <Money pence={l.amount_pence} className="shrink-0 pt-0.5" />
        </>
    );
}

/** The banks a new account can be at here: card providers are left out (a card statement can't be imported from PDF). */
const bankNames: Record<string, string> = {
    starling: 'Starling',
    revolut: 'Revolut',
    monzo: 'Monzo',
    wise: 'Wise',
    paypal: 'PayPal',
    other: 'Another bank',
};

function Group({ title, rows, open, children }: { title: string; rows: number; open?: boolean; children: ReactNode }) {
    if (rows === 0) return null;
    return (
        <details open={open} className="rounded-xl border px-4 py-2">
            <summary className="flex min-h-10 cursor-pointer items-center text-sm font-medium">
                {title} ({rows})
            </summary>
            <ul className="divide-y text-sm">{children}</ul>
        </details>
    );
}

function NewAccount({ documentId, last4, providers, onDone }: { documentId: number; last4: string | null; providers: string[]; onDone: () => void }) {
    const [form, setForm] = useState({ name: '', provider: 'other', last4: last4 ?? '' });
    const [busy, setBusy] = useState(false);
    const save = () => {
        setBusy(true);
        router.post(
            `/imports/statements/${documentId}/account/new`,
            { name: form.name, kind: 'bank', provider: form.provider, last4: form.last4 || null },
            { preserveScroll: true, onSuccess: onDone, onError: failed, onFinish: () => setBusy(false) },
        );
    };
    return (
        <div className="bg-muted/40 space-y-3 rounded-lg p-3">
            <div className="space-y-1">
                <Label htmlFor="new-name">Name</Label>
                <Input
                    id="new-name"
                    value={form.name}
                    placeholder="Business current account"
                    onChange={(e) => setForm({ ...form, name: e.target.value })}
                />
            </div>
            <div className="grid grid-cols-2 gap-3">
                <div className="space-y-1">
                    <Label htmlFor="new-provider">Bank</Label>
                    <NativeSelect id="new-provider" value={form.provider} onChange={(e) => setForm({ ...form, provider: e.target.value })}>
                        {providers
                            .filter((p) => p in bankNames)
                            .map((p) => (
                                <option key={p} value={p}>
                                    {bankNames[p]}
                                </option>
                            ))}
                    </NativeSelect>
                </div>
                <div className="space-y-1">
                    <Label htmlFor="new-last4">Account number ends</Label>
                    <Input
                        id="new-last4"
                        inputMode="numeric"
                        maxLength={4}
                        value={form.last4}
                        onChange={(e) => setForm({ ...form, last4: e.target.value.replace(/\D/g, '') })}
                    />
                </div>
            </div>
            <Button className="h-10" disabled={busy || form.name.trim() === ''} onClick={save}>
                {busy ? 'Adding…' : 'Add account'}
            </Button>
        </div>
    );
}

function AccountPicker({ s, documentId, providers }: { s: StatementPreview; documentId: number; providers: string[] }) {
    const [remember, setRemember] = useState(false);
    const [adding, setAdding] = useState(s.account.list.length === 0);
    const choose = (id: number, keep: boolean = remember) =>
        router.post(`/imports/statements/${documentId}/account`, { account_id: id, remember: keep }, { preserveScroll: true, onError: failed });
    // Ticked after the account was picked: saved then, not only with the next pick.
    const tickRemember = (v: boolean) => {
        setRemember(v);
        if (v && s.account.selected !== null) choose(s.account.selected, true);
    };
    return (
        <section className="space-y-2 rounded-xl border p-4">
            <h2 className="font-semibold">Which account is it?</h2>
            {s.account.reason && <p className="text-muted-foreground text-sm">{s.account.reason}</p>}
            <ul className="space-y-1">
                {s.account.list.map((a) => (
                    <li key={a.id}>
                        <label className="hover:bg-muted/50 flex min-h-11 cursor-pointer items-center gap-3 rounded-lg px-2">
                            <input
                                type="radio"
                                name="account"
                                className="size-5"
                                checked={s.account.selected === a.id}
                                onChange={() => choose(a.id)}
                            />
                            <span className="min-w-0">
                                <span className="block">
                                    {a.name}
                                    {a.last4 ? <span className="text-muted-foreground"> · ending {a.last4}</span> : null}
                                </span>
                                {a.why && <span className="text-muted-foreground block text-xs">{a.why}</span>}
                            </span>
                        </label>
                    </li>
                ))}
            </ul>
            {s.last4 && (
                <label className="flex min-h-10 items-center gap-2 text-sm">
                    <input type="checkbox" className="size-5" checked={remember} onChange={(e) => tickRemember(e.target.checked)} />
                    Remember that this account’s number ends {s.last4}
                </label>
            )}
            {adding ? (
                <NewAccount documentId={documentId} last4={s.last4} providers={providers} onDone={() => setAdding(false)} />
            ) : (
                <Button variant="ghost" className="h-10 px-2" onClick={() => setAdding(true)}>
                    Add a new account
                </Button>
            )}
        </section>
    );
}

export default function StatementPage({ document: doc, statement: s, looks, batch, ai, providers }: StatementPageProps) {
    const [ticked, setTicked] = useState<number[]>([]);
    const [busy, setBusy] = useState(false);
    const period = s ? statementPeriod(s.period) : null;
    const imported = batch && (batch.status === 'committed' || batch.status === 'quarantined');
    const held = s ? s.check.status !== 'passed' || s.counts.ungrounded > 0 : false;
    const toImport = s ? s.counts.new + ticked.length : 0;

    const readIt = () => {
        setBusy(true);
        router.post(`/imports/statements/${doc.id}/read`, {}, { preserveScroll: true, onError: failed, onFinish: () => setBusy(false) });
    };
    const hide = () => {
        setBusy(true);
        router.post(`/imports/statements/${doc.id}/hide`, {}, { onError: failed, onFinish: () => setBusy(false) });
    };
    const notStatement = () =>
        askFirst({
            title: 'Not a bank statement?',
            description: 'It leaves the list of statements waiting to import, and Expend won’t treat it as one again.',
            confirm: 'Not a bank statement',
            send: (_v, on) => router.post(`/imports/statements/${doc.id}/not-a-statement`, {}, on),
        });
    const importIt = () => {
        if (!s || s.account.selected === null) return;
        setBusy(true);
        router.post(
            `/imports/statements/${doc.id}/import`,
            { account_id: s.account.selected, include: ticked, plan_hash: s.plan_hash },
            { onError: failed, onFinish: () => setBusy(false) },
        );
    };

    return (
        <AppLayout
            breadcrumbs={[
                { title: 'Import', href: '/imports' },
                { title: doc.name, href: `/imports/statements/${doc.id}` },
            ]}
        >
            <Head title={doc.name} />
            <div className="mx-auto w-full max-w-3xl space-y-4 p-4 pb-28 md:p-6 md:pb-28">
                <div className="min-w-0">
                    <h1 className="text-xl font-semibold tracking-tight [overflow-wrap:anywhere]">
                        {s?.bank ?? 'Bank statement'}
                        {s?.last4 ? ` · account ending ${s.last4}` : ''}
                    </h1>
                    <p className="text-muted-foreground text-sm">
                        {[period, s ? methodWords[s.method] : null, s?.sort_code ? `sort code ${s.sort_code}` : null].filter(Boolean).join(' · ')}
                    </p>
                    <Link href={`/documents/${doc.id}`} className="text-muted-foreground inline-flex min-h-10 items-center gap-1 text-sm underline">
                        <FileText className="size-4" /> {doc.name}
                    </Link>
                </div>

                {imported && batch && (
                    <Box tone={batch.status === 'quarantined' ? 'warn' : 'ok'}>
                        {batch.status === 'quarantined'
                            ? `Held for checking on ${day(batch.at)}, in ${batch.account}. Accept it with a reason or discard it on the Imports page.`
                            : `Imported into ${batch.account} on ${day(batch.at)} (${batch.imported} ${batch.imported === 1 ? 'line' : 'lines'}). Undo it on the Imports page.`}{' '}
                        <Link href="/imports" className="underline">
                            Go to Imports
                        </Link>
                    </Box>
                )}

                {!s || s.dismissed ? (
                    <Box tone="plain">
                        <p>
                            {s?.dismissed
                                ? 'You said this isn’t a bank statement.'
                                : looks
                                  ? 'Expend hasn’t read this statement yet.'
                                  : 'This PDF doesn’t read like a bank statement.'}
                        </p>
                        <Button className="mt-3 h-10" disabled={busy} onClick={readIt}>
                            Read it as a statement anyway
                        </Button>
                    </Box>
                ) : (
                    <>
                        {s.error && s.status !== 'read' && (
                            <Box tone={s.needs === 'cannot' ? 'bad' : 'warn'}>
                                <p>{s.error}</p>
                                {s.needs === 'cannot' && !imported && !s.hidden && (
                                    <Button variant="outline" className="mt-3 h-10" disabled={busy} onClick={hide}>
                                        Take it off the waiting list
                                    </Button>
                                )}
                                {s.hidden && <p className="mt-1">You took it off the waiting list.</p>}
                            </Box>
                        )}
                        {s.refusal && <Box tone="bad">{s.refusal}</Box>}

                        {(s.needs === 'ai_read' || s.needs === 'budget' || s.status === 'partial') && !imported && (
                            <Box tone="warn">
                                <p>
                                    {s.status === 'partial'
                                        ? 'Some lines couldn’t be checked against the statement’s text. Reading it again may help.'
                                        : 'Expend couldn’t read every line from the text alone. AI can read it; each line it finds is checked word for word against the statement.'}
                                </p>
                                {ai.allowed ? (
                                    <Button className="mt-3 h-10" disabled={busy} onClick={readIt}>
                                        <Sparkles /> {busy ? 'Reading…' : `Read with AI (${about(ai.about_pence)})`}
                                    </Button>
                                ) : (
                                    <p className="text-muted-foreground mt-2">
                                        AI reading is off. Turn it on in Settings › AI, or import the CSV from your bank.
                                    </p>
                                )}
                            </Box>
                        )}

                        {s.lines.length > 0 && (
                            <Box tone={s.check.status === 'passed' ? 'ok' : 'bad'}>
                                <p className="flex items-center gap-2 font-medium">
                                    {s.check.status === 'passed' ? (
                                        <>
                                            <CheckCircle2 className="size-4 text-emerald-600" /> It adds up
                                        </>
                                    ) : (
                                        <>
                                            <AlertTriangle className="size-4 text-rose-600" /> It doesn’t add up
                                        </>
                                    )}
                                </p>
                                <p className="mt-1">
                                    {s.opening !== null && s.closing !== null
                                        ? `Opening ${money(s.opening)}, closing ${money(s.closing)}.`
                                        : 'No opening and closing balance found.'}{' '}
                                    {s.check.status !== 'passed' && (s.check.notes ?? '')}
                                </p>
                                {held && !imported && (
                                    <p className="mt-1">
                                        Importing would hold it for you to check. Nothing from it counts until you accept it with a reason or discard
                                        it.
                                    </p>
                                )}
                            </Box>
                        )}

                        {s.status !== 'failed' && !imported && <AccountPicker s={s} documentId={doc.id} providers={providers} />}

                        {s.lines.length > 0 && (
                            <>
                                <p className="text-sm">
                                    {s.lines.length} {s.lines.length === 1 ? 'line' : 'lines'}: {s.counts.new} new, {s.counts.same} already in Expend
                                    {s.counts.maybe ? `, ${s.counts.maybe} to check` : ''}
                                    {s.counts.ungrounded ? `, ${s.counts.ungrounded} not found in its text` : ''}
                                    {s.counts.locked ? `. ${s.counts.locked} fall in a locked tax year` : ''}.
                                </p>
                                {s.counts.held > 0 && !imported && (
                                    <Box tone="warn">
                                        {s.counts.held === 1 ? '1 line' : `${s.counts.held} lines`} from another import of this account and period{' '}
                                        {s.counts.held === 1 ? 'is' : 'are'} held for checking on the Imports page. If you accept that import later,
                                        Expend leaves out any line that’s also on this statement, so nothing counts twice.
                                    </Box>
                                )}
                                <Group title="New" rows={s.counts.new} open>
                                    {s.lines
                                        .filter((l) => l.state === 'new')
                                        .map((l) => (
                                            <Line key={l.index} l={l} />
                                        ))}
                                </Group>
                                <Group title="Check these: tick to import them too" rows={s.counts.maybe} open>
                                    {s.lines
                                        .filter((l) => l.state === 'maybe')
                                        .map((l) => (
                                            <Line
                                                key={l.index}
                                                l={l}
                                                tick={ticked.includes(l.index)}
                                                onTick={(v) => setTicked(v ? [...ticked, l.index] : ticked.filter((i) => i !== l.index))}
                                            />
                                        ))}
                                </Group>
                                <Group title="Already in Expend" rows={s.counts.same}>
                                    {s.lines
                                        .filter((l) => l.state === 'same')
                                        .map((l) => (
                                            <Line key={l.index} l={l} />
                                        ))}
                                </Group>
                                <Group title="Not found in the statement’s text" rows={s.counts.ungrounded} open>
                                    {s.lines
                                        .filter((l) => l.state === 'ungrounded')
                                        .map((l) => (
                                            <Line key={l.index} l={l} />
                                        ))}
                                </Group>
                                <Group title="In Expend but not on this statement" rows={s.missing.length}>
                                    {s.missing.map((m) => (
                                        <li key={m.id} className="flex items-start gap-3 py-2">
                                            <span className="min-w-0 flex-1">
                                                <span className="block [overflow-wrap:anywhere]">{m.description}</span>
                                                <span className="text-muted-foreground block text-xs">
                                                    {day(m.date)} · from {m.source}
                                                </span>
                                            </span>
                                            <Money pence={m.amount_pence} className="shrink-0" />
                                        </li>
                                    ))}
                                </Group>
                            </>
                        )}

                        {!imported && (
                            <Button variant="link" className="text-muted-foreground h-10 px-0" onClick={notStatement}>
                                Not a bank statement
                            </Button>
                        )}

                        {s.ok && !imported && (
                            <div className="bg-background/95 fixed inset-x-0 bottom-0 z-20 border-t p-3 backdrop-blur md:static md:border-0 md:bg-transparent md:p-0">
                                <div className="mx-auto max-w-3xl space-y-1">
                                    <Button
                                        className={cn('h-11 w-full md:w-auto', held && 'bg-rose-700 text-white hover:bg-rose-800')}
                                        disabled={busy || s.account.selected === null || toImport === 0}
                                        onClick={importIt}
                                    >
                                        {s.account.selected === null
                                            ? 'Choose the account first'
                                            : toImport === 0
                                              ? 'Nothing new to import'
                                              : held
                                                ? 'Import and hold for checking'
                                                : `Import ${toImport} ${toImport === 1 ? 'line' : 'lines'}`}
                                    </Button>
                                    {held && toImport > 0 && (
                                        <p className="text-muted-foreground text-xs">
                                            Nothing from it counts until you accept it with a reason or discard it.
                                        </p>
                                    )}
                                </div>
                            </div>
                        )}
                    </>
                )}
            </div>
        </AppLayout>
    );
}
