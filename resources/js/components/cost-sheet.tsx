import { ResponsiveSheet, SheetBody, SheetFooter } from '@/components/calendar-pick/responsive-sheet';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { day, money } from '@/lib/format';
import { cn } from '@/lib/utils';
import { type SharedData } from '@/types';
import { type CostChipKey, type CostExpense, type CostPrice, type CostRow } from '@/types/clients';
import { Link, router } from '@inertiajs/react';
import { useId, useState } from 'react';

/** What each chip a cost is listed under says. */
export const CHIP_WORDS: Record<CostChipKey, string> = {
    to_charge: 'To charge',
    on_draft: 'On a draft',
    charged: 'Charged',
    to_claim: 'To claim',
    not_charged: 'Not charged',
    elsewhere: 'Charged another way',
};

const CHIP_TONES: Record<CostChipKey, string> = {
    to_charge: 'bg-amber-100 text-amber-900 dark:bg-amber-950 dark:text-amber-200',
    on_draft: 'bg-sky-100 text-sky-900 dark:bg-sky-950 dark:text-sky-200',
    charged: 'bg-emerald-100 text-emerald-900 dark:bg-emerald-950 dark:text-emerald-200',
    to_claim: 'bg-amber-100 text-amber-900 dark:bg-amber-950 dark:text-amber-200',
    not_charged: 'bg-muted text-neutral-700 dark:text-neutral-300',
    elsewhere: 'bg-muted text-neutral-700 dark:text-neutral-300',
};

/** A cost's chip: where it stands for charging. */
export function CostChip({ chip, className }: { chip: CostChipKey; className?: string }) {
    return (
        <span
            className={cn(
                'inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium',
                CHIP_TONES[chip] ?? CHIP_TONES.not_charged,
                className,
            )}
        >
            {CHIP_WORDS[chip] ?? chip}
        </span>
    );
}

/** A cost's amount, or its quantity for the job's own work (days, hours). A booking with no price says so, never £0.00. */
export function costAmount(c: CostRow): string {
    if (c.amount_minor !== null) return money(Math.abs(c.amount_minor), c.currency);
    if (c.kind === 'booking') return 'No price';
    // A trip is in miles; the job's own work has no price here (the job's fee or rate gives it).
    if (c.quantity && c.kind === 'trip') return `${c.quantity.replace(/\.00$/, '')} miles`;
    return '';
}

/** The payment (or hand-entered expense) behind a cost, for its drawer; null for a booking, a trip or the job's work. */
export function paymentOfCost(c: CostRow): { source: 'bank' | 'manual'; id: number } | null {
    const m = /^(tx|exp):(\d+)/.exec(c.ref);
    return m ? { source: m[1] === 'tx' ? 'bank' : 'manual', id: parseInt(m[2], 10) } : null;
}

/** Where a booking's price came from, in words. */
function priceWords(price: CostPrice): string {
    const covers =
        price.covers > 0 ? ` It covers ${price.covers === 1 ? 'the other journey' : `${price.covers} other journeys`} on the same booking too.` : '';
    switch (price.by) {
        case 'you':
            return (
                (price.read_minor !== null
                    ? `You set it. The email said ${money(price.read_minor, price.currency)}.`
                    : 'You set it. The email gave no price.') + covers
            );
        case 'email':
            return 'Read from the email’s payment details.' + covers;
        case 'booking':
            return 'From the booking details in the email.' + covers;
        case 'ai':
            return 'Read from the email by AI: check it.' + covers;
        case 'with':
            return `Paid with ${price.with ?? 'another journey on the same booking'}: one price covers both.`;
        default:
            return 'The email gave no price. Set it here.';
    }
}

/**
 * A booking's price on its cost sheet: where it came from, Change the price (your own, kept apart from the email's:
 * reading the email again never changes it) and Use the email's price. Its draft invoice follows, unless you typed
 * that line's price yourself.
 */
function PriceBox({ cost, onSaved }: { cost: CostRow; onSaved: () => void }) {
    const uid = useId();
    const price = cost.price as CostPrice;
    const [value, setValue] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    const [problem, setProblem] = useState<string | null>(null);
    const post = (path: string, body: Record<string, string> = {}) => {
        setBusy(true);
        setProblem(null);
        router.post(`/travel/${price.item_id}/${path}`, body, {
            preserveScroll: true,
            onSuccess: (page) => {
                const error = (page.props as unknown as SharedData).flash?.error;
                if (error) setProblem(error);
                else {
                    setValue(null);
                    onSaved();
                }
            },
            onError: (errors) => setProblem(Object.values(errors)[0] ?? 'That didn’t save. Try again.'),
            onFinish: () => setBusy(false),
        });
    };
    const current = cost.amount_minor !== null ? money(Math.abs(cost.amount_minor), cost.currency) : null;
    // On an invoice you've sent: that invoice won't change.
    const sent = cost.status === 'on_invoice';

    return (
        <div className="space-y-2 rounded-lg border p-3">
            <p className="flex items-baseline justify-between gap-2 text-sm">
                <span className="font-medium">Price</span>
                <span className="tabular-nums">{current ?? 'No price'}</span>
            </p>
            <p className="text-muted-foreground text-xs">{price.by === 'with' && price.why ? price.why : priceWords(price)}</p>
            {price.why && price.by !== 'with' && price.by !== null && <p className="text-xs text-amber-800 dark:text-amber-300">{price.why}</p>}
            {value !== null ? (
                <form
                    className="space-y-2"
                    onSubmit={(e) => {
                        e.preventDefault();
                        post('price', { amount: value });
                    }}
                >
                    <label className="text-sm font-medium" htmlFor={`${uid}-price`}>
                        New price ({price.currency === 'GBP' ? '£' : price.currency})
                    </label>
                    <Input
                        id={`${uid}-price`}
                        autoFocus
                        className="h-11"
                        inputMode="decimal"
                        autoComplete="off"
                        maxLength={20}
                        placeholder="0.00"
                        value={value}
                        onChange={(e) => setValue(e.target.value)}
                    />
                    {sent ? (
                        <p className="text-xs text-amber-800 dark:text-amber-300">
                            {cost.note ? `${cost.note.replace(/^On /, 'It’s on ')}, sent already` : 'It’s on an invoice you’ve sent'}: that invoice
                            won’t change. A higher price puts the rest on the next draft; a lower one doesn’t give anything back.
                        </p>
                    ) : (
                        <p className="text-muted-foreground text-xs">Its draft invoice follows, unless you typed that line’s price yourself.</p>
                    )}
                    <div className="flex flex-wrap gap-2">
                        <Button type="submit" className="h-11" disabled={busy || value.trim() === ''}>
                            Save price
                        </Button>
                        <Button type="button" variant="outline" className="h-11" disabled={busy} onClick={() => setValue(null)}>
                            Cancel
                        </Button>
                    </div>
                </form>
            ) : (
                <div className="flex flex-wrap gap-2">
                    <Button
                        variant="outline"
                        className="h-11"
                        disabled={busy}
                        onClick={() => setValue(cost.amount_minor !== null ? (Math.abs(cost.amount_minor) / 100).toFixed(2) : '')}
                    >
                        {current ? 'Change the price' : 'Set the price'}
                    </Button>
                    {price.by === 'you' && (
                        <Button variant="ghost" className="h-11" disabled={busy} onClick={() => post('price/reset')}>
                            Use the email’s price
                        </Button>
                    )}
                </div>
            )}
            {problem && (
                <p className="text-sm text-rose-700 dark:text-rose-400" role="alert">
                    {problem}
                </p>
            )}
        </div>
    );
}

/**
 * A hand-added expense on its cost sheet: Change it (its amount, date and description), audited as yours. The job's
 * totals follow, and so does its draft invoice, unless you typed that line's amount yourself. Not in a locked year;
 * one split into parts of your own keeps its amount. A bank line never comes here: its amount is the bank's.
 */
function ExpenseBox({ expense, onSaved }: { expense: CostExpense; onSaved: () => void }) {
    const uid = useId();
    const [form, setForm] = useState<{ amount: string; spent_on: string; description: string } | null>(null);
    const [busy, setBusy] = useState(false);
    const [problem, setProblem] = useState<string | null>(null);
    const symbol = expense.currency === 'GBP' ? '£' : expense.currency;
    const save = () => {
        if (!form) return;
        setBusy(true);
        setProblem(null);
        router.patch(
            `/expenses/${expense.id}`,
            { ...form, amount: expense.amount_editable ? form.amount : '' },
            {
                preserveScroll: true,
                onSuccess: (page) => {
                    const error = (page.props as unknown as SharedData).flash?.error;
                    if (error) setProblem(error);
                    else {
                        setForm(null);
                        onSaved();
                    }
                },
                onError: (errors) => setProblem(Object.values(errors)[0] ?? 'That didn’t save. Try again.'),
                onFinish: () => setBusy(false),
            },
        );
    };

    if (form === null) {
        return (
            <div className="space-y-2 rounded-lg border p-3">
                <p className="text-muted-foreground text-xs">An expense you added.{expense.why ? ` ${expense.why}` : ''}</p>
                {expense.editable && (
                    <Button
                        variant="outline"
                        className="h-11"
                        onClick={() => setForm({ amount: expense.amount, spent_on: expense.date, description: expense.description })}
                    >
                        Change it
                    </Button>
                )}
            </div>
        );
    }

    return (
        <form
            className="space-y-3 rounded-lg border p-3"
            onSubmit={(e) => {
                e.preventDefault();
                save();
            }}
        >
            {expense.amount_editable && (
                <div className="space-y-1.5">
                    <label className="text-sm font-medium" htmlFor={`${uid}-amount`}>
                        Amount ({symbol})
                    </label>
                    <Input
                        id={`${uid}-amount`}
                        className="h-11"
                        inputMode="decimal"
                        autoComplete="off"
                        maxLength={20}
                        value={form.amount}
                        onChange={(e) => setForm({ ...form, amount: e.target.value })}
                    />
                    <p className="text-muted-foreground text-xs">The whole expense, not only this job’s part.</p>
                </div>
            )}
            <div className="space-y-1.5">
                <label className="text-sm font-medium" htmlFor={`${uid}-date`}>
                    Date paid
                </label>
                <Input
                    id={`${uid}-date`}
                    type="date"
                    className="h-11"
                    value={form.spent_on}
                    onChange={(e) => setForm({ ...form, spent_on: e.target.value })}
                />
            </div>
            <div className="space-y-1.5">
                <label className="text-sm font-medium" htmlFor={`${uid}-what`}>
                    What it was
                </label>
                <Input
                    id={`${uid}-what`}
                    className="h-11"
                    maxLength={500}
                    value={form.description}
                    onChange={(e) => setForm({ ...form, description: e.target.value })}
                />
            </div>
            <p className="text-muted-foreground text-xs">
                The job’s totals follow, and its draft invoice too, unless you typed that line’s amount yourself.
            </p>
            <div className="flex flex-wrap gap-2">
                <Button type="submit" className="h-11" disabled={busy}>
                    Save
                </Button>
                <Button type="button" variant="outline" className="h-11" disabled={busy} onClick={() => setForm(null)}>
                    Cancel
                </Button>
            </div>
            {problem && (
                <p className="text-sm text-rose-700 dark:text-rose-400" role="alert">
                    {problem}
                </p>
            )}
        </form>
    );
}

/**
 * "Business: it's on Spring tour", for a cost on a job (your rule: a cost on a job is a business expense). A payment
 * Expend only suggested for the job isn't decided yet, so it says so.
 */
export function businessWords(c: CostRow): string | null {
    // A mileage trip on the sheet is a business trip on its job (one you marked personal isn't a cost of the job).
    if (c.job_title && c.kind === 'trip') return `Business: it’s on ${c.job_title}.`;
    if (!c.job_title || !['cost', 'credit', 'booking'].includes(c.kind)) return null;
    if (c.kind !== 'booking' && !c.confirmed) return `Suggested for ${c.job_title}, not decided yet.`;
    return `Business: it’s on ${c.job_title}.`;
}

/** What to do to change it: open the payment (or the expense you added), the stay on Stays and travel, or the trip on Mileage. */
function changeWords(c: CostRow, payment: { source: 'bank' | 'manual' } | null): string {
    if (c.kind === 'trip') return 'To change that, open Mileage.';
    if (!payment) return 'To change that, open Stays and travel and take it off the job.';
    const what = payment.source === 'manual' ? 'the expense' : 'the payment';
    return c.kind !== 'booking' && !c.confirmed ? `To accept it or change it, open ${what}.` : `To change that, open ${what}.`;
}

/**
 * One cost's choices: Charge to Acme (it goes on their next draft), Not charged, Charged another way… (with a note),
 * Claimed (on their expense form), back to the usual arrangement, and Open the payment. Only what fits where it stands
 * is offered (the server's list). "Charge to" is only ever the job's own paying client.
 */
export function CostSheet({
    cost,
    clientName,
    clientId,
    onClose,
    onOpenPayment,
}: {
    cost: CostRow | null;
    /** Who pays: the job's client, or the client whose page this is. */
    clientName: string | null;
    clientId: number | null;
    onClose: () => void;
    onOpenPayment?: (target: { source: 'bank' | 'manual'; id: number }) => void;
}) {
    const uid = useId();
    const [note, setNote] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    const [problem, setProblem] = useState<string | null>(null);
    const close = () => {
        setNote(null);
        setProblem(null);
        onClose();
    };
    const send = (path: string, body: Record<string, string | number | null> = {}) => {
        if (!cost) return;
        setBusy(true);
        setProblem(null);
        router.post(`/costs/${cost.id}/${path}`, body, {
            preserveScroll: true,
            onSuccess: (page) => {
                const error = (page.props as unknown as SharedData).flash?.error;
                if (error) setProblem(error);
                else close();
            },
            onError: (errors) => setProblem(Object.values(errors)[0] ?? 'That didn’t save. Try again.'),
            onFinish: () => setBusy(false),
        });
    };
    const payment = cost ? paymentOfCost(cost) : null;
    const actions = cost?.actions ?? [];
    const who = clientName ?? 'the client';

    return (
        <ResponsiveSheet
            open={cost !== null}
            onOpenChange={(o) => !o && close()}
            title={cost?.description ?? 'Cost'}
            description={
                cost
                    ? [cost.date && !cost.description.includes(day(cost.date)) ? day(cost.date) : null, costAmount(cost)].filter(Boolean).join(' · ')
                    : undefined
            }
        >
            {cost && (
                <>
                    <SheetBody className="space-y-3">
                        <p className="flex flex-wrap items-center gap-2 text-sm">
                            <CostChip chip={cost.chip} />
                            {cost.note && <span className="text-muted-foreground">{cost.note}</span>}
                        </p>
                        {note === null && cost.price && <PriceBox key={cost.ref} cost={cost} onSaved={close} />}
                        {note === null && businessWords(cost) && (
                            <p className="text-sm">
                                {businessWords(cost)} <span className="text-muted-foreground">{changeWords(cost, payment)}</span>
                            </p>
                        )}
                        {note === null && cost.expense && <ExpenseBox key={cost.ref} expense={cost.expense} onSaved={close} />}
                        {note === null && payment && (
                            <p className="text-muted-foreground text-xs">
                                {payment.source === 'bank'
                                    ? 'From your bank, so its amount can’t change. To change how much of it is for this job, open the payment.'
                                    : 'To change how much of it is for this job, open it.'}
                            </p>
                        )}
                        {note === null ? (
                            <div className="grid gap-2">
                                {actions.includes('recharge') && (
                                    <Button
                                        className="h-auto min-h-11 justify-start py-2 text-left whitespace-normal max-md:min-h-11"
                                        disabled={busy}
                                        onClick={() => send('charge', { charge: 'recharge', client_id: clientId })}
                                    >
                                        Charge to {who}
                                    </Button>
                                )}
                                {actions.includes('claimed') && (
                                    <Button variant="outline" className="h-11 justify-start" disabled={busy} onClick={() => send('claimed')}>
                                        Claimed on their expense form
                                    </Button>
                                )}
                                {actions.includes('no_charge') && (
                                    <Button
                                        variant="outline"
                                        className="h-11 justify-start"
                                        disabled={busy}
                                        onClick={() => send('charge', { charge: 'no_charge' })}
                                    >
                                        Not charged
                                    </Button>
                                )}
                                {actions.includes('elsewhere') && (
                                    <Button variant="outline" className="h-11 justify-start" disabled={busy} onClick={() => setNote('')}>
                                        Charged another way…
                                    </Button>
                                )}
                                {actions.includes('clear') && (
                                    <Button variant="ghost" className="h-11 justify-start" disabled={busy} onClick={() => send('clear')}>
                                        Back to the usual arrangement
                                    </Button>
                                )}
                                {actions.length === 0 && !cost.price && (
                                    <p className="text-muted-foreground text-sm">Nothing to decide: it’s on an invoice already.</p>
                                )}
                            </div>
                        ) : (
                            <div className="space-y-1.5">
                                <label className="text-sm font-medium" htmlFor={`${uid}-note`}>
                                    How was it charged? (optional)
                                </label>
                                <Input
                                    id={`${uid}-note`}
                                    autoFocus
                                    className="h-11"
                                    maxLength={250}
                                    placeholder="For example: on their crew sheet"
                                    value={note}
                                    onChange={(e) => setNote(e.target.value)}
                                />
                                <p className="text-muted-foreground text-xs">It won’t be offered on an invoice.</p>
                            </div>
                        )}
                        {problem && (
                            <p className="text-sm text-rose-700 dark:text-rose-400" role="alert">
                                {problem}
                            </p>
                        )}
                    </SheetBody>
                    <SheetFooter className="flex flex-col gap-2 sm:flex-row-reverse">
                        {note !== null ? (
                            <>
                                <Button className="h-11" disabled={busy} onClick={() => send('charge', { charge: 'elsewhere', note })}>
                                    Save
                                </Button>
                                <Button variant="outline" className="h-11" onClick={() => setNote(null)}>
                                    Back
                                </Button>
                            </>
                        ) : payment && onOpenPayment ? (
                            <Button
                                variant="outline"
                                className="h-11"
                                onClick={() => {
                                    close();
                                    onOpenPayment(payment);
                                }}
                            >
                                Open the payment
                            </Button>
                        ) : cost.ref.startsWith('travel:') ? (
                            <Button variant="outline" className="h-11" asChild>
                                <Link href="/travel">Open Stays and travel</Link>
                            </Button>
                        ) : cost.ref.startsWith('trip:') ? (
                            <Button variant="outline" className="h-11" asChild>
                                <Link href="/mileage">Open Mileage</Link>
                            </Button>
                        ) : (
                            <Button variant="outline" className="h-11" onClick={close}>
                                Close
                            </Button>
                        )}
                    </SheetFooter>
                </>
            )}
        </ResponsiveSheet>
    );
}
