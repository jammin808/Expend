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
import {
    statementPeriod,
    type StatementDirection,
    type StatementKind,
    type StatementLineRow,
    type StatementPageProps,
    type StatementPreview,
} from '@/types/statements';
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

/** Where you say which way a line's money went: set by the page, or null when it can't be changed now. */
type Choose = ((l: StatementLineRow, d: StatementDirection, suggested: boolean) => void) | null;

function Line({
    l,
    tick,
    onTick,
    choose,
    busy,
    card,
}: {
    l: StatementLineRow;
    tick?: boolean;
    onTick?: (v: boolean) => void;
    choose: Choose;
    busy: boolean;
    card: boolean;
}) {
    // A line you can tick: the whole row is the tap target, not only the box.
    const Row = onTick ? 'label' : 'div';
    return (
        <li className="py-2">
            <Row className={cn('flex items-start gap-3', onTick && 'min-h-11 cursor-pointer')}>
                {onTick && <input type="checkbox" className="mt-1 size-5 shrink-0" checked={tick} onChange={(e) => onTick(e.target.checked)} />}
                <LineText l={l} />
            </Row>
            {(l.unsure || l.direction !== null) && <Direction l={l} choose={choose} busy={busy} card={card} />}
        </li>
    );
}

const directionWords: Record<StatementDirection, string> = { in: 'Money in', out: 'Money out' };

/**
 * Money in or money out, for a line the statement's text didn't settle: two buttons, your choice shown, and Expend's
 * suggestion where the balances settle it (pressing Use this makes the same choice; nothing is chosen for you).
 */
function Direction({ l, choose, busy, card }: { l: StatementLineRow; choose: Choose; busy: boolean; card: boolean }) {
    return (
        <div className="mt-2 space-y-2 rounded-lg bg-amber-50 p-2 text-sm dark:bg-amber-950/30">
            <p className="text-xs">
                {l.direction
                    ? `You said ${directionWords[l.direction].toLowerCase()}.${choose ? ' You can change it until you import.' : ''}`
                    : card
                      ? 'Was this money in (a payment or refund) or money out (spending)?'
                      : 'Was this money in or money out?'}
            </p>
            <div className="grid grid-cols-2 gap-2" role="group" aria-label="Money in or out">
                {(['in', 'out'] as const).map((d) => (
                    <Button
                        key={d}
                        variant={l.direction === d ? 'default' : 'outline'}
                        aria-pressed={l.direction === d}
                        className="h-11"
                        disabled={!choose || busy || l.direction === d}
                        onClick={() => choose?.(l, d, false)}
                    >
                        {directionWords[d]}
                    </Button>
                ))}
            </div>
            {l.suggest && l.direction === null && (
                <div className="flex flex-wrap items-center justify-between gap-2">
                    <span className="text-xs">{directionWords[l.suggest]} makes it add up.</span>
                    {choose && (
                        <Button variant="outline" className="h-10" disabled={busy} onClick={() => choose(l, l.suggest!, true)}>
                            Use this
                        </Button>
                    )}
                </div>
            )}
        </div>
    );
}

function LineText({ l }: { l: StatementLineRow }) {
    return (
        <>
            <span className="min-w-0 flex-1">
                <span className="block [overflow-wrap:anywhere]">{l.description}</span>
                <span className="text-muted-foreground block text-xs">
                    {day(l.date)}
                    {l.posted && l.posted !== l.date ? ` · went through ${day(l.posted)}` : ''}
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

/** Who a new account can be with here: banks for a bank statement, card providers for a card statement. */
const providerNames: Record<StatementKind, Record<string, string>> = {
    bank: {
        starling: 'Starling',
        revolut: 'Revolut',
        monzo: 'Monzo',
        wise: 'Wise',
        paypal: 'PayPal',
        other: 'Another bank',
    },
    credit_card: {
        amex: 'American Express',
        capital_one: 'Capital One',
        other: 'Another card provider',
    },
};

/** "bank statement" or "card statement". */
const noun = (kind: StatementKind) => (kind === 'credit_card' ? 'card statement' : 'bank statement');

/** A card's balance as its statement says it: "£512.30 owed", "£12.50 in credit" or "nothing owed" (owed above zero). */
const owedText = (pence: number) => (pence > 0 ? `${money(pence)} owed` : pence < 0 ? `${money(-pence)} in credit` : 'nothing owed');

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

/** "Starling Alex", "Starling Alex and Starling Joint". */
const accountNames = (list: { name: string }[]) =>
    list.length < 2
        ? (list[0]?.name ?? '')
        : `${list
              .slice(0, -1)
              .map((a) => a.name)
              .join(', ')} and ${list[list.length - 1].name}`;

function NewAccount({
    documentId,
    last4,
    providers,
    sameBank,
    bank,
    kind,
    onDone,
}: {
    documentId: number;
    last4: string | null;
    providers: string[];
    sameBank: { id: number; name: string }[];
    bank: string | null;
    kind: StatementKind;
    onDone: () => void;
}) {
    const card = kind === 'credit_card';
    const names = providerNames[kind];
    // The card provider the statement names, where Expend knows it.
    const guess = card && bank ? (/american express|amex/i.test(bank) ? 'amex' : /capital one/i.test(bank) ? 'capital_one' : 'other') : 'other';
    const [form, setForm] = useState({ name: '', provider: guess, last4: last4 ?? '' });
    const [busy, setBusy] = useState(false);
    const url = `/imports/statements/${documentId}/account/new`;
    // A card statement's new account is a credit card; a bank statement's is a bank account.
    const data = { name: form.name, kind, provider: form.provider, last4: form.last4 || null };
    const save = () => {
        // Another account at the statement's bank already: ask first (its lines aren't checked against a new one).
        if (sameBank.length > 0) {
            askFirst({
                title: bank ? `Add another ${bank} ${card ? 'card' : 'account'}?` : `Add another ${card ? 'card' : 'account'}?`,
                description: `You already have ${accountNames(sameBank)}. Lines already there won’t be checked against the new ${card ? 'card' : 'account'}, so a line could end up in both.`,
                confirm: 'Add it anyway',
                cancel: 'Go back',
                send: (_v, on) =>
                    router.post(
                        url,
                        { ...data, confirm_same_bank: true },
                        {
                            preserveScroll: true,
                            ...on,
                            onSuccess: (page) => {
                                on.onSuccess(page);
                                onDone();
                            },
                        },
                    ),
            });
            return;
        }
        setBusy(true);
        router.post(url, data, { preserveScroll: true, onSuccess: onDone, onError: failed, onFinish: () => setBusy(false) });
    };
    return (
        <div className="bg-muted/40 space-y-3 rounded-lg p-3">
            <div className="space-y-1">
                <Label htmlFor="new-name">Name</Label>
                <Input
                    id="new-name"
                    value={form.name}
                    placeholder={card ? 'Business credit card' : 'Business current account'}
                    onChange={(e) => setForm({ ...form, name: e.target.value })}
                />
            </div>
            <div className="grid grid-cols-2 gap-3">
                <div className="space-y-1">
                    <Label htmlFor="new-provider">{card ? 'Card provider' : 'Bank'}</Label>
                    <NativeSelect id="new-provider" value={form.provider} onChange={(e) => setForm({ ...form, provider: e.target.value })}>
                        {providers
                            .filter((p) => p in names)
                            .map((p) => (
                                <option key={p} value={p}>
                                    {names[p]}
                                </option>
                            ))}
                    </NativeSelect>
                </div>
                <div className="space-y-1">
                    <Label htmlFor="new-last4">{card ? 'Card number ends' : 'Account number ends'}</Label>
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
                {busy ? 'Adding…' : card ? 'Add card' : 'Add account'}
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
            <h2 className="font-semibold">{s.kind === 'credit_card' ? 'Which card is it?' : 'Which account is it?'}</h2>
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
            {s.warnings.length > 0 && (
                <div className="space-y-1 rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm dark:border-amber-900 dark:bg-amber-950/30">
                    {s.warnings.map((w) => (
                        <p key={w} className="flex items-start gap-2">
                            <AlertTriangle className="mt-0.5 size-4 shrink-0 text-amber-600" /> {w}
                        </p>
                    ))}
                </div>
            )}
            {s.last4 && (
                <label className="flex min-h-10 items-center gap-2 text-sm">
                    <input type="checkbox" className="size-5" checked={remember} onChange={(e) => tickRemember(e.target.checked)} />
                    Remember that this {s.kind === 'credit_card' ? 'card' : 'account'}’s number ends {s.last4}
                </label>
            )}
            {adding ? (
                <NewAccount
                    documentId={documentId}
                    last4={s.last4}
                    providers={providers}
                    sameBank={s.same_bank}
                    bank={s.bank}
                    kind={s.kind}
                    onDone={() => setAdding(false)}
                />
            ) : (
                <Button variant="ghost" className="h-10 px-2" onClick={() => setAdding(true)}>
                    {s.kind === 'credit_card' ? 'Add a new card' : 'Add a new account'}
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
    const covered = s?.covered ?? null;
    const card = s?.kind === 'credit_card';
    const kind: StatementKind = s?.kind ?? 'bank';
    // Lines still waiting for you to say money in or out: the statement isn't checked yet, not "doesn't add up".
    const unsureLeft = s ? s.unsure > 0 && s.check.status !== 'passed' : false;
    const other: StatementKind = card ? 'bank' : 'credit_card';

    // Money in or out on a line: yours to say until the statement is imported (or marked done).
    const choose: Choose =
        imported || covered || !s
            ? null
            : (l, direction, suggested) => {
                  setBusy(true);
                  router.post(
                      `/imports/statements/${doc.id}/direction`,
                      { line: l.key, direction, suggested },
                      { preserveScroll: true, onError: failed, onFinish: () => setBusy(false) },
                  );
              };
    const cover = () => {
        if (!s || s.account.selected === null) return;
        setBusy(true);
        router.post(
            `/imports/statements/${doc.id}/done`,
            { account_id: s.account.selected, plan_hash: s.plan_hash },
            { preserveScroll: true, onError: failed, onFinish: () => setBusy(false) },
        );
    };
    const uncover = () => {
        setBusy(true);
        router.post(`/imports/statements/${doc.id}/not-done`, {}, { preserveScroll: true, onError: failed, onFinish: () => setBusy(false) });
    };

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
            title: `Not a ${noun(kind)}?`,
            description: 'It leaves the list of statements waiting to import, and Expend won’t treat it as one again.',
            confirm: `Not a ${noun(kind)}`,
            send: (_v, on) => router.post(`/imports/statements/${doc.id}/not-a-statement`, {}, on),
        });
    // You say it's the other kind (a card statement read as a bank's, or the other way round): read again as that.
    const switchKind = () =>
        askFirst({
            title: `Read it as a ${noun(other)}?`,
            description:
                other === 'credit_card'
                    ? 'Expend reads it again as a card statement: spending as money out, payments and refunds as money in, its balances as what you owe. Nothing is imported.'
                    : 'Expend reads it again as a bank statement: its own money in and out and its running balance. Nothing is imported.',
            confirm: `It’s a ${noun(other)}`,
            send: (_v, on) => router.post(`/imports/statements/${doc.id}/kind`, { kind: other }, on),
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
                        {s?.bank ?? (card ? 'Card statement' : 'Bank statement')}
                        {s?.last4 ? ` · ${card ? 'card' : 'account'} ending ${s.last4}` : ''}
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
                                ? 'You said this isn’t a statement.'
                                : looks
                                  ? 'Expend hasn’t read this statement yet.'
                                  : 'This PDF doesn’t read like a bank or card statement.'}
                        </p>
                        <Button className="mt-3 h-10" disabled={busy} onClick={readIt}>
                            Read it as a statement anyway
                        </Button>
                    </Box>
                ) : (
                    <>
                        {/* While lines wait for you to say money in or out, the box below says so: no second message. */}
                        {s.error && s.status !== 'read' && s.needs !== 'direction' && (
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

                        {covered && !imported && (
                            <Box tone="ok">
                                <p className="flex items-center gap-2 font-medium">
                                    <CheckCircle2 className="size-4 text-emerald-600" /> Already in Expend
                                </p>
                                <p className="mt-1">
                                    You marked it done on {day(covered.at)}
                                    {covered.account ? `, checked against ${covered.account}` : ''}. Every line was already there, so nothing was
                                    imported.
                                </p>
                                <Button variant="outline" className="mt-3 h-10" disabled={busy} onClick={uncover}>
                                    Not done after all
                                </Button>
                            </Box>
                        )}

                        {s.needs === 'direction' && !imported && (
                            <Box tone="warn">
                                <p>
                                    Expend couldn’t tell whether {s.unsure === 1 ? '1 line was' : `${s.unsure} lines were`} money in or out. Press
                                    Money in or Money out on {s.unsure === 1 ? 'it' : 'each one'} below.
                                    {ai.allowed ? ' Or AI can read the statement instead.' : ''}
                                </p>
                                {ai.allowed && (
                                    <Button variant="outline" className="mt-3 h-10" disabled={busy} onClick={readIt}>
                                        <Sparkles /> {busy ? 'Reading…' : `Read with AI (${about(ai.about_pence)})`}
                                    </Button>
                                )}
                            </Box>
                        )}

                        {(s.needs === 'ai_read' || s.needs === 'budget' || s.status === 'partial') && !imported && !covered && (
                            <Box tone="warn">
                                <p>
                                    {s.status === 'partial' && s.method === 'text'
                                        ? 'It doesn’t add up with the money in or out you chose. Check the lines you set, or AI can read it instead.'
                                        : s.status === 'partial'
                                          ? 'Some lines couldn’t be checked against the statement’s text. Reading it again may help.'
                                          : 'Expend couldn’t read every line from the text alone. AI can read it; each line it finds is checked word for word against the statement.'}
                                </p>
                                {ai.allowed ? (
                                    <Button className="mt-3 h-10" disabled={busy} onClick={readIt}>
                                        <Sparkles /> {busy ? 'Reading…' : `Read with AI (${about(ai.about_pence)})`}
                                    </Button>
                                ) : (
                                    <p className="text-muted-foreground mt-2">
                                        AI reading is off. Turn it on in Settings › AI, or import the CSV from your {card ? 'card provider' : 'bank'}.
                                    </p>
                                )}
                            </Box>
                        )}

                        {s.lines.length > 0 && (
                            <Box tone={s.check.status === 'passed' ? 'ok' : unsureLeft ? 'warn' : 'bad'}>
                                <p className="flex items-center gap-2 font-medium">
                                    {s.check.status === 'passed' ? (
                                        <>
                                            <CheckCircle2 className="size-4 text-emerald-600" /> It adds up
                                        </>
                                    ) : unsureLeft ? (
                                        <>
                                            <AlertTriangle className="size-4 text-amber-600" /> Not checked yet
                                        </>
                                    ) : (
                                        <>
                                            <AlertTriangle className="size-4 text-rose-600" /> It doesn’t add up
                                        </>
                                    )}
                                </p>
                                <p className="mt-1">
                                    {/* The check's own words already give the balances when it doesn't add up. */}
                                    {s.check.status !== 'passed' && !unsureLeft && s.check.notes
                                        ? s.check.notes
                                        : s.opening !== null && s.closing !== null
                                          ? card
                                              ? `Previous balance ${owedText(s.opening)}, new balance ${owedText(s.closing)}.`
                                              : `Opening ${money(s.opening)}, closing ${money(s.closing)}.`
                                          : card
                                            ? 'No previous and new balance found.'
                                            : 'No opening and closing balance found.'}
                                    {unsureLeft ? ' Say money in or out on each line Expend couldn’t tell, then it checks again.' : ''}
                                </p>
                                {held && !imported && (
                                    <p className="mt-1">
                                        Importing would hold it for you to check. Nothing from it counts until you accept it with a reason or discard
                                        it.
                                    </p>
                                )}
                            </Box>
                        )}

                        {s.status !== 'failed' && !imported && !covered && <AccountPicker s={s} documentId={doc.id} providers={providers} />}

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
                                            <Line key={l.index} l={l} choose={choose} busy={busy} card={card} />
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
                                                choose={choose}
                                                busy={busy}
                                                card={card}
                                                onTick={(v) => setTicked(v ? [...ticked, l.index] : ticked.filter((i) => i !== l.index))}
                                            />
                                        ))}
                                </Group>
                                <Group title="Already in Expend" rows={s.counts.same} open={s.lines.some((l) => l.state === 'same' && l.unsure)}>
                                    {s.lines
                                        .filter((l) => l.state === 'same')
                                        .map((l) => (
                                            <Line key={l.index} l={l} choose={choose} busy={busy} card={card} />
                                        ))}
                                </Group>
                                <Group title="Not found in the statement’s text" rows={s.counts.ungrounded} open>
                                    {s.lines
                                        .filter((l) => l.state === 'ungrounded')
                                        .map((l) => (
                                            <Line key={l.index} l={l} choose={choose} busy={busy} card={card} />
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
                            <div className="flex flex-wrap gap-x-6">
                                {!covered && (
                                    <Button variant="link" className="text-muted-foreground h-10 px-0" disabled={busy} onClick={switchKind}>
                                        This is a {noun(other)}
                                    </Button>
                                )}
                                <Button variant="link" className="text-muted-foreground h-10 px-0" onClick={notStatement}>
                                    Not a {noun(kind)}
                                </Button>
                            </div>
                        )}

                        {s.ok && !imported && !covered && (
                            <div className="bg-background/95 fixed inset-x-0 bottom-0 z-20 border-t p-3 backdrop-blur md:static md:border-0 md:bg-transparent md:p-0">
                                <div className="mx-auto max-w-3xl space-y-1">
                                    {s.account.selected !== null && toImport === 0 && !held ? (
                                        // Nothing new: every line is in the account already (or a "maybe" left unticked).
                                        <Button className="h-auto min-h-11 w-full whitespace-normal md:w-auto" disabled={busy} onClick={cover}>
                                            Everything’s already in Expend – mark it done
                                        </Button>
                                    ) : (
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
                                    )}
                                    {held && toImport > 0 && (
                                        <p className="text-muted-foreground text-xs">
                                            Nothing from it counts until you accept it with a reason or discard it.
                                        </p>
                                    )}
                                    {held && toImport === 0 && s.account.selected !== null && (
                                        <p className="text-muted-foreground text-xs">
                                            Every line Expend could check is already in Expend, but the statement doesn’t all check out, so it can’t
                                            be marked done yet.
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
