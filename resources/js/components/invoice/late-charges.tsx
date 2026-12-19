import { toast } from '@/components/toaster';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Collapsible, CollapsibleContent, CollapsibleTrigger } from '@/components/ui/collapsible';
import { day, money } from '@/lib/format';
import { cn } from '@/lib/utils';
import { type SharedData } from '@/types';
import { type IssuedView, type LateCharges } from '@/types/invoices';
import { Link, router } from '@inertiajs/react';
import { ChevronRight } from 'lucide-react';
import { type ReactNode, useId, useState } from 'react';

/** Interest is a year's rate over 365 days, whatever the year (resources/tax/late-payment.json year_days). */
const YEAR_DAYS = 365;

/** "30 June 2026": the reference date and the law's dates, written out. */
function longDay(iso: string | null | undefined): string {
    if (!iso) return '';
    return new Date(iso + 'T12:00:00').toLocaleDateString('en-GB', { day: 'numeric', month: 'long', year: 'numeric' });
}

/** "11.75%", "12%", "4%": a rate without the zeros it doesn't need. */
function pct(value: string | number | null | undefined): string {
    if (value === null || value === undefined || value === '') return '';
    return `${Number(Number(value).toFixed(2))}%`;
}

/** "43p" under a pound, "less than 1p" under a penny, else "£1.23". */
function perDay(minor: number): string {
    if (minor < 1) return 'less than 1p';
    return minor < 100 ? `${minor}p` : money(minor);
}

/** Words that start a sentence, with a capital ("less than 1p" → "Less than 1p"). */
function sentence(words: string): string {
    return words.charAt(0).toUpperCase() + words.slice(1);
}

/** The first reference date Expend has a Bank Rate for (Invoices\BankRate::FIRST). */
const FIRST_RATE = '2022-12-31';

/** "3 Nov to 12 Dec 2026", the first date's year only when it differs. */
function span(from: string, to: string): string {
    return `${day(from, from.slice(0, 4) !== to.slice(0, 4))} to ${day(to)}`;
}

/** The server's message after a press, from the page it answered with. */
function said(page: { props: unknown }): string | null {
    return (page.props as SharedData).flash?.success ?? null;
}

/** The card's new fingerprint, from the page the press answered with (the Undo is tied to it). */
function fpAfter(page: { props: unknown }): string | null {
    return (page.props as { issued?: IssuedView | null }).issued?.late_charges?.fp ?? null;
}

/**
 * Late-payment charges you could claim on an overdue invoice to a business (Late Payment of Commercial Debts
 * (Interest) Act 1998): interest so far and the fixed sum, and "Add these to my next reminder". A tick sends nothing
 * and changes no draft: the next reminder made carries them, and you read it before it goes. Under the reminder
 * buttons of a sent invoice (InvoiceController::issuedView's late_charges).
 */
export function LateChargesCard({ invoice, lc }: { invoice: { id: number; number: string | null }; lc: LateCharges }) {
    const id = useId();
    const [busy, setBusy] = useState<string | null>(null);
    const name = lc.client?.name ?? 'the client';
    const about = lc.state === 'provisional' ? 'about ' : '';
    const figures = lc.state === 'ready' || lc.state === 'provisional';
    const clientPage = lc.client ? `/clients/${lc.client.id}#details` : null;

    const refused = (errors: Record<string, string>) => toast(Object.values(errors)[0] ?? 'That didn’t save. Try again.', 'error');

    /** Tick or untick, tied to the card as shown; the toast's Undo flips it back, tied to the card as it is then. */
    const claim = (on: boolean, fp: string, withUndo = true) => {
        setBusy('claim');
        router.post(
            `/invoices/${invoice.id}/late-claim`,
            { on, fp },
            {
                preserveScroll: true,
                onSuccess: (page) => {
                    const message = said(page);
                    const next = fpAfter(page);
                    if (withUndo && message && next && (message.startsWith('Added.') || message.startsWith('Taken off.')))
                        toast(message, 'success', { label: 'Undo', run: () => claim(!on, next, false) });
                },
                onError: refused,
                onFinish: () => setBusy(null),
            },
        );
    };

    /** Change the client (who they are, their own terms) from here; "Their terms set their own" carries Undo. */
    const patchClient = (key: string, data: Record<string, string | boolean | null>, undo: Record<string, string | boolean | null> | null) => {
        if (!lc.client) return;
        const url = `/clients/${lc.client.id}`;
        setBusy(key);
        router.patch(url, data, {
            preserveScroll: true,
            onSuccess: (page) => {
                const message = said(page);
                if (undo && message?.startsWith('Saved.'))
                    toast(message, 'success', { label: 'Undo', run: () => router.patch(url, undo, { preserveScroll: true, onError: refused }) });
            },
            onError: refused,
            onFinish: () => setBusy(null),
        });
    };

    const writeAgain = () => {
        setBusy('remind');
        router.post(`/invoices/${invoice.id}/reminder`, {}, { preserveScroll: true, onError: refused, onFinish: () => setBusy(null) });
    };

    // The reminder in your Gmail drafts doesn't carry the charges a reminder would carry now (whatever the state):
    // said, with "Write the reminder again" (make() replaces Expend's own unedited draft).
    const draft = lc.draft_differs ? (
        <div className="space-y-2">
            <Note>
                {lc.on && lc.paragraph
                    ? lc.draft_has
                        ? 'The reminder already in your Gmail drafts asks for late-payment charges with figures that no longer match.'
                        : 'The reminder already in your Gmail drafts doesn’t include them.'
                    : 'The reminder already in your Gmail drafts still asks for late-payment charges.'}
            </Note>
            <Button variant="outline" className="h-11" disabled={busy !== null} onClick={writeAgain}>
                Write the reminder again
            </Button>
        </div>
    ) : null;
    // When it was ticked, so a tick kept while the card was hidden (paid, then not) never comes back without a word.
    const tickedOn = lc.ticked_on ? ` on ${day(lc.ticked_on)}` : '';
    /** A tick these charges can't go out with: said, with the way to clear it. */
    const clearTick = (words: string) => (
        <div className="space-y-2">
            <Note>{words}</Note>
            <Button variant="outline" className="h-11" disabled={busy !== null} onClick={() => claim(false, lc.fp)}>
                Clear the tick
            </Button>
        </div>
    );
    // In the states that never carry charges (a person, their own terms, not pounds, no client, not said yet): a tick
    // still on would hold back one-tap Send out of sight, so it's shown here.
    const kept = lc.on ? clearTick(`You ticked these${tickedOn}. They won’t go in a reminder.`) : null;
    /** A grey line on its own, or in a card with the tick still on or the note about the draft. */
    const line = (node: ReactNode) =>
        draft || kept ? (
            <Card id="late-charges">
                {node}
                {kept}
                {draft}
            </Card>
        ) : (
            <div id="late-charges" className="scroll-mt-24">
                {node}
            </div>
        );

    // The states with one grey line.
    if (lc.state === 'not_gbp') return line(<Line>Late-payment charges: Expend works these out for invoices in pounds only.</Line>);
    if (lc.state === 'no_client')
        return line(
            <Line>
                Late-payment charges: not shown, because there’s no client on this invoice or its job. Whether the law allows them depends on who the
                client is.
            </Line>,
        );
    if (lc.state === 'own_terms')
        return line(
            <Line action={clientPage && <ChangeLink href={clientPage} />}>
                Late-payment charges: not shown, because {name}’s terms set their own interest.
            </Line>,
        );
    if (lc.state === 'person')
        return line(
            <Line action={clientPage && <ChangeLink href={clientPage} />}>
                Late-payment charges: none, because {name} is a person, not a business.
            </Line>,
        );

    if (lc.state === 'ask_type')
        return (
            <Card id="late-charges">
                <h3 className="font-medium">Is {name} a business?</h3>
                <p className="text-sm">
                    If they are, the law lets you add interest and a fixed sum to overdue invoices. Sole traders and public bodies count as
                    businesses; a private person paying for themselves doesn’t.
                </p>
                <div className="flex flex-col gap-2 sm:flex-row">
                    <Button
                        variant="outline"
                        className="h-11"
                        disabled={busy !== null}
                        onClick={() => patchClient('type', { client_type: 'business' }, null)}
                    >
                        A business
                    </Button>
                    <Button
                        variant="outline"
                        className="h-11"
                        disabled={busy !== null}
                        onClick={() => patchClient('type', { client_type: 'individual' }, null)}
                    >
                        A person
                    </Button>
                </div>
                {kept}
                {draft}
            </Card>
        );

    // Can't be worked out (money paid back or waiting in the Inbox, no rate, no dates): why, and the tick can still be
    // taken off.
    if (!figures)
        return (
            <Card id="late-charges">
                <h3 className="font-medium">Late-payment charges</h3>
                <p className="text-sm">
                    {lc.state === 'paid_back' ? (
                        `You paid back ${money(lc.refunded_minor ?? 0)} against this invoice, so chasing it would ask for money that isn’t owed, and Expend doesn’t work out late-payment charges for it. Void it if the work was cancelled, or close it if the rest isn’t owed.`
                    ) : lc.state === 'waiting' ? (
                        <>
                            {money(lc.waiting_minor ?? 0)} that may be for this invoice is waiting in the{' '}
                            <Link href="/inbox" className="underline underline-offset-2">
                                Inbox
                            </Link>
                            . Decide it first, then the charges are worked out again.
                        </>
                    ) : lc.state === 'no_dates' ? (
                        'Expend can’t tell when the payments came in, so it can’t work out the interest.'
                    ) : lc.held ? (
                        `The Bank of England rate for ${longDay(lc.ref_date)} in Expend doesn’t match the Bank of England’s own, so these are held until it’s fixed.`
                    ) : lc.ref_date && lc.ref_date < FIRST_RATE ? (
                        'Expend has Bank of England rates from 31 December 2022 only, so it can’t work out interest that started before 2023.'
                    ) : (
                        `Expend doesn’t have the Bank of England rate for ${longDay(lc.ref_date)} yet, so it can’t work out the interest.`
                    )}
                </p>
                {lc.on &&
                    (lc.state === 'paid_back' ? (
                        // Money paid back: they won't be worked out for it, so the tick is only there to be cleared.
                        clearTick(`You ticked these${tickedOn}, before the money went back. They won’t go in a reminder.`)
                    ) : (
                        <>
                            <Note>
                                {lc.state === 'waiting'
                                    ? `Ticked${tickedOn}. Once you’ve decided the money in the Inbox, Expend works them out again, and your next reminder asks for them if they’re still owed.`
                                    : `Ticked${tickedOn}, but your next reminder won’t include them until Expend can work them out.`}
                            </Note>
                            <Tick
                                id={`${id}-tick`}
                                checked
                                disabled={busy !== null}
                                onChange={() => claim(false, lc.fp)}
                                help="Untick to leave them out."
                            />
                        </>
                    ))}
                {draft}
                <Footer checkedOn={lc.checked_on ?? null} />
            </Card>
        );

    const notReady = lc.state === 'provisional';
    const segments = lc.segments ?? [];
    const uplift = lc.rate && lc.bank_rate ? Math.round((Number(lc.rate) - Number(lc.bank_rate)) * 100) / 100 : 8;
    const reason = `The Bank of England rate for ${longDay(lc.ref_date)} isn’t confirmed yet, so these can’t go in a reminder until it is. Expend checks each day.`;

    return (
        <Card id="late-charges">
            <div className="space-y-1">
                <h3 className="font-medium">Late-payment charges you could claim</h3>
                <p className="text-sm">
                    {name} is a business and this invoice is {lc.days} {lc.days === 1 ? 'day' : 'days'} overdue, so the law lets you add interest and
                    a fixed sum.
                </p>
            </div>

            <dl className="divide-y rounded-lg border text-sm">
                <Row label="Interest so far" value={`${about}${money(lc.interest_minor ?? 0)}`} />
                <Row label="Fixed sum" value={money(lc.fixed_minor ?? 0)} />
                <Row label="Total on top" value={`${about}${money(lc.total_minor ?? 0)}`} strong />
            </dl>

            <p className="text-muted-foreground text-sm">
                {pct(lc.rate)} a year: {pct(uplift)} plus the Bank of England rate of {pct(lc.bank_rate)} on {longDay(lc.ref_date)}.{' '}
                {sentence(perDay(lc.daily_minor ?? 0))} a day while it’s unpaid.
                {lc.band ? ` The fixed sum is for a debt ${lc.band}, once per invoice.` : ''}
            </p>

            {segments.length > 0 && (
                <Collapsible>
                    <CollapsibleTrigger className="group -mx-2 flex min-h-11 items-center gap-1 rounded-md px-2 text-sm font-medium">
                        <ChevronRight className="size-4 shrink-0 transition-transform group-data-[state=open]:rotate-90" aria-hidden />
                        Show the sums
                    </CollapsibleTrigger>
                    <CollapsibleContent>
                        <ul className="text-muted-foreground space-y-1.5 text-sm break-words">
                            {segments.map((s) => (
                                <li key={s.from} className="tabular-nums">
                                    {span(s.from, s.to)}: {money(s.balance_pence)} × {pct(lc.rate)} × {s.days} {s.days === 1 ? 'day' : 'days'} ÷{' '}
                                    {YEAR_DAYS} = {money(s.pence)} (rounded down to the penny)
                                </li>
                            ))}
                            {lc.due_on && <li>Interest starts the day after it was due ({day(lc.due_on)}).</li>}
                            {segments.length > 1 && <li>Each payment lowers the amount from the next day.</li>}
                        </ul>
                    </CollapsibleContent>
                </Collapsible>
            )}

            {notReady && <Note>{lc.on ? `Ticked${tickedOn}, but your next reminder won’t include them until the rate is confirmed.` : reason}</Note>}

            <Tick
                id={`${id}-tick`}
                checked={lc.on}
                // Not ready: it can be taken off, not put on.
                disabled={busy !== null || (notReady && !lc.on)}
                reason={notReady && !lc.on ? 'You can tick this once the rate is confirmed.' : null}
                onChange={(v) => claim(v, lc.fp)}
                help={
                    lc.on
                        ? `You ticked these${tickedOn}. Your next reminder will ask for them. Untick to leave them out.`
                        : 'Nothing is sent now. Your next reminder will ask for them, and you’ll see the words before it goes.'
                }
            />

            {draft}

            {lc.client && (
                <div className="space-y-2">
                    <p className="text-muted-foreground text-sm">Only if your agreement with {name} doesn’t set its own interest for late payment.</p>
                    <Button
                        variant="outline"
                        className="h-11"
                        disabled={busy !== null}
                        onClick={() =>
                            patchClient('terms', { own_interest_terms: true }, { own_interest_terms: lc.client?.own_interest_terms ?? null })
                        }
                    >
                        Their terms set their own
                    </Button>
                </div>
            )}

            <Footer checkedOn={lc.checked_on ?? null} />
        </Card>
    );
}

function Card({ id, children }: { id?: string; children: ReactNode }) {
    return (
        <div id={id} className="scroll-mt-24 space-y-3 rounded-xl border p-3">
            {children}
        </div>
    );
}

/** One grey line; its Change link sits beside it, or under it on a phone, so its 44px height doesn't stretch a line of text. */
function Line({ children, action }: { children: ReactNode; action?: ReactNode }) {
    if (!action) return <p className="text-muted-foreground text-sm">{children}</p>;

    return (
        <div className="text-muted-foreground flex flex-wrap items-center gap-x-2 text-sm">
            <p>{children}</p>
            {action}
        </div>
    );
}

function ChangeLink({ href }: { href: string }) {
    return (
        <Link href={href} className="text-foreground inline-flex min-h-11 items-center underline underline-offset-2">
            Change
        </Link>
    );
}

function Row({ label, value, strong = false }: { label: string; value: string; strong?: boolean }) {
    return (
        <div className={cn('flex items-baseline justify-between gap-3 px-3 py-2', strong && 'font-semibold')}>
            <dt>{label}</dt>
            <dd className="tabular-nums">{value}</dd>
        </div>
    );
}

function Note({ children }: { children: ReactNode }) {
    return <p className="rounded-xl bg-amber-50 p-3 text-sm text-amber-900 dark:bg-amber-950 dark:text-amber-200">{children}</p>;
}

/** "Add these to my next reminder": the whole row is the label; when it can't be ticked, the reason is its description. */
function Tick({
    id,
    checked,
    disabled,
    reason = null,
    help,
    onChange,
}: {
    id: string;
    checked: boolean;
    disabled: boolean;
    reason?: string | null;
    help: string;
    onChange: (on: boolean) => void;
}) {
    return (
        <label
            htmlFor={id}
            className={cn(
                'flex min-h-11 items-start gap-3 rounded-lg border p-3',
                // Not faded as a whole when it can't be ticked: its words stay readable, only the box shows it's off.
                disabled ? 'cursor-not-allowed' : 'hover:bg-muted/50 cursor-pointer',
            )}
        >
            <Checkbox
                id={id}
                className="mt-0.5"
                checked={checked}
                disabled={disabled}
                aria-disabled={disabled || undefined}
                aria-describedby={`${id}-help`}
                onCheckedChange={(v) => onChange(v === true)}
            />
            <span className="min-w-0 space-y-0.5">
                <span className="block text-sm font-medium">Add these to my next reminder</span>
                <span id={`${id}-help`} className="text-muted-foreground block text-xs">
                    {reason ?? help}
                </span>
            </span>
        </label>
    );
}

function Footer({ checkedOn }: { checkedOn: string | null }) {
    return (
        <p className="text-muted-foreground text-xs">
            Late Payment of Commercial Debts (Interest) Act 1998.{checkedOn ? ` Bank of England rate checked ${day(checkedOn)}.` : ''}
        </p>
    );
}
