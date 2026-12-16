import { ResponsiveSheet, SheetBody, SheetFooter } from '@/components/calendar-pick/responsive-sheet';
import { toast, useFlashClaim } from '@/components/toaster';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { type SheetEntry } from '@/lib/back-guard';
import { hushVisit, withoutLinks } from '@/lib/todo';
import { cn } from '@/lib/utils';
import { type SharedData } from '@/types';
import { router } from '@inertiajs/react';
import { Loader2 } from 'lucide-react';
import { useEffect, useId, useRef, useState } from 'react';

/**
 * "Are you sure?" in the app's own sheet (a bottom sheet on a phone, a dialog on a computer) instead of the browser's
 * pop-ups: a title, a plain line saying what happens, maybe a box to fill in (a note, a reason, a date), the button
 * that does it and Cancel. The sheet waits for the server's answer: it closes when it's done, and stays open with the
 * server's words when it's refused or there's no answer, so you can try again.
 *
 * A page asks in one call: askFirst({ title, confirm, send: (value, on) => router.delete(url, { preserveScroll, ...on }) }).
 */

/** A box to fill in before the button does anything. */
export type ConfirmField = {
    kind: 'text' | 'textarea' | 'date';
    label: string;
    placeholder?: string;
    /** It must be filled in. */
    required?: boolean;
    /** Why what's in it won't do, in words, or null when it will. */
    check?: (value: string) => string | null;
    /** For a date: the first and last day it takes (YYYY-MM-DD). */
    min?: string;
    max?: string;
    maxLength?: number;
};

type VisitOptions = NonNullable<Parameters<typeof router.visit>[1]>;

/**
 * What the sheet gives a press: the visit's options, to spread into the router call's (its callbacks, and replace: the
 * answer takes the place of the sheet's entry in the browser's history, see lib/back-guard), stillWanted() for a press
 * that waits for something first (log out after sending what's on the phone): false once the sheet was closed (Cancel,
 * the X, Esc, Back), so it stops there and does nothing more; and leave() for a press that leaves the app's pages (a
 * full page load): the sheet's entry comes off first, so Back from there comes back to the page.
 */
export type SheetVisit = {
    onSuccess: NonNullable<VisitOptions['onSuccess']>;
    onError: NonNullable<VisitOptions['onError']>;
    onFinish: NonNullable<VisitOptions['onFinish']>;
    onCancelToken: NonNullable<VisitOptions['onCancelToken']>;
    replace: boolean;
    stillWanted: () => boolean;
    leave: () => Promise<void>;
};

/**
 * Send the request, with `on` spread into its options so the sheet hears the answer. A send that makes no request (it
 * stopped, or it was refused before asking the server) just returns, or throws a Refused with the words to show.
 */
export type SendIt = (value: string, on: SheetVisit) => void | Promise<void>;

/** Thrown by a send that won't go ahead: the sheet stays open and shows its words. */
export class Refused extends Error {}

export type ConfirmAsk = {
    title: string;
    /** What happens, in a line or two. */
    description?: string;
    field?: ConfirmField;
    /** The main button's words, and what it sends. */
    confirm: string;
    destructive?: boolean;
    send: SendIt;
    /** More choices, each its own full-width button under the main one (log out: keep them, delete them). */
    more?: { label: string; destructive?: boolean; send: SendIt }[];
    /** Cancel's words. */
    cancel?: string;
    /** Where focus goes when it closes, for a sheet opened after a wait (log out); otherwise what had focus as it opened. */
    focusBack?: HTMLElement | null;
};

let show: ((ask: ConfirmAsk) => void) | null = null;

/** What to give focus back to: a menu item is gone once its menu closes, so then the button that opened the menu. */
export function focusTarget(el: Element | null): HTMLElement | null {
    if (!(el instanceof HTMLElement) || el === document.body) return null;
    const menu = el.closest<HTMLElement>('[role=menu]');
    return (menu?.id && document.querySelector<HTMLElement>(`[aria-controls="${CSS.escape(menu.id)}"]`)) || el;
}

/**
 * The sheet's own words for an answer that carried none of the server's (an error page, not the page back with its
 * message), by its status: null for one these don't cover (said as for any other press).
 */
export function sheetWords(status: number): string | null {
    if (status === 404) return 'That’s no longer there: it may have been removed already. Reload the page to see what’s there now.';
    if (status === 409) return 'That’s changed since the page loaded. Reload the page and try again.';
    if (status === 419) return 'This page has been open a long time. Reload it and try again.';
    if (status === 401 || status === 403) return 'You’ve been signed out. Sign in again, then try again.';
    if (status >= 500) return 'Something went wrong on Expend’s side. Try again in a minute.';
    return null;
}

/** The same page, whatever its #part. */
const sameAddress = (a: string, b: string) => a.split('#')[0] === b.split('#')[0];

/** Ask before doing it, in the app's sheet. */
export function askFirst(ask: ConfirmAsk) {
    if (show) show(ask);
    else console.error('askFirst: no ConfirmHost on this page');
}

/** What's in the box, or why it won't do: the page's own words (check) first, then the general ones. */
function fieldProblem(field: ConfirmField, value: string): string | null {
    if (value === '') return field.required ? (field.kind === 'date' ? 'Pick a day.' : (field.check?.('') ?? 'Fill this in first.')) : null;
    if (field.kind === 'date' && !/^\d{4}-\d{2}-\d{2}$/.test(value)) return 'Pick a day.';
    const own = field.check?.(value);
    if (own) return own;
    if (field.kind === 'date') {
        if (field.min && value < field.min) return 'Pick a later day.';
        if (field.max && value > field.max) return 'Pick an earlier day.';
    }
    if (field.maxLength && value.length > field.maxLength) return `That’s too long: ${field.maxLength} characters at most.`;
    return null;
}

/**
 * The one sheet each page's askFirst opens (in the app layout, next to the toaster). It stays put while the page
 * behind it reloads, so a refusal can be shown in it.
 */
export function ConfirmHost() {
    const [ask, setAsk] = useState<ConfirmAsk | null>(null);
    const [open, setOpen] = useState(false);
    const [value, setValue] = useState('');
    const [busy, setBusy] = useState<number | null>(null);
    const [problem, setProblem] = useState<string | null>(null);
    const [fieldError, setFieldError] = useState<string | null>(null);
    const pressing = useRef(false);
    const isOpen = useRef(false);
    // Each opening of the sheet: a press from an earlier one is no longer wanted.
    const opening = useRef(0);
    // What had focus when it opened (the button that asked), given it back when it closes.
    const opener = useRef<HTMLElement | null>(null);
    const waiting = useRef(false);
    const refused = useRef<string | null>(null);
    const box = useRef<HTMLInputElement & HTMLTextAreaElement>(null);
    // The sheet's entry in the browser's history while it's open, so the phone's Back closes it (lib/back-guard).
    const entry = useRef<SheetEntry | null>(null);
    // The press on its way: the page it was pressed on, and how to stop waiting for its answer.
    const sending = useRef<{ from: string; cancel: (() => void) | null } | null>(null);
    const id = useId();

    useEffect(() => {
        show = (a) => {
            opener.current = a.focusBack ?? focusTarget(document.activeElement);
            opening.current++;
            setAsk(a);
            setValue('');
            setProblem(null);
            setFieldError(null);
            setBusy(null);
            pressing.current = false;
            refused.current = null;
            isOpen.current = true;
            setOpen(true);
        };
        return () => {
            show = null;
        };
    }, []);

    // A refusal that comes back as the page's message is shown here, not as a toast as well.
    useFlashClaim((flash) => isOpen.current && !!flash.error && !flash.success && (waiting.current || flash.error === refused.current));

    const close = () => {
        isOpen.current = false;
        setOpen(false);
        // Back held down went past the page while its press was on its way: that page shows, so the answer isn't waited
        // for (it would take that page's place). Back to the page itself, or Cancel, leaves the answer to show here.
        const away = sending.current;
        if (away && !sameAddress(window.location.href, away.from)) away.cancel?.();
    };

    const press = (index: number, send: SendIt) => {
        // Two taps (or a tap while it's still sending) send it once.
        if (!ask || pressing.current) return;
        const typed = ask.field?.kind === 'date' ? value : value.trim();
        if (ask.field) {
            const wrong = fieldProblem(ask.field, typed);
            setFieldError(wrong);
            if (wrong) {
                box.current?.focus();
                return;
            }
        }
        pressing.current = true;
        waiting.current = true;
        refused.current = null;
        setBusy(index);
        setProblem(null);
        let answered = false;
        const hush = hushVisit();
        const mine = opening.current;
        const stillWanted = () => isOpen.current && opening.current === mine;
        const trip = { from: window.location.href, cancel: null as (() => void) | null };
        sending.current = trip;
        // Refused, or no answer: the sheet stays open with the words, and its history entry is still on for Back (or goes
        // back on, if it came off).
        const say = (words: string) => {
            if (!isOpen.current) return toast(words, 'error');
            setProblem(words);
            if (stillWanted()) entry.current?.again();
        };
        const done = () => {
            hush.stop();
            if (sending.current === trip) sending.current = null;
            if (opening.current !== mine) return;
            waiting.current = false;
            pressing.current = false;
            setBusy(null);
        };
        const on: SheetVisit = {
            stillWanted,
            // The sheet's entry stays on the history while it's sent, so Back still only closes the sheet (the answer
            // then shows as a toast); the answer takes the entry's place.
            replace: entry.current?.answerReplaces() ?? false,
            onCancelToken: (token) => (trip.cancel = () => token.cancel()),
            leave: () => entry.current?.leave() ?? Promise.resolve(),
            onSuccess: (page) => {
                answered = true;
                // Answered: nothing left to stop, wherever the answer went.
                trip.cancel = null;
                const flash = (page.props as unknown as SharedData).flash;
                if (flash?.error && !flash.success) {
                    refused.current = flash.error;
                    if (isOpen.current) say(withoutLinks(flash.error).text);
                    return;
                }
                close();
            },
            onError: (errors) => {
                answered = true;
                say(Object.values(errors)[0] || 'That wasn’t accepted, so nothing was done.');
            },
            onFinish: (visit) => {
                done();
                if (!answered && !visit.cancelled && !visit.interrupted) say(hush.words(sheetWords));
            },
        };
        Promise.resolve()
            .then(() => (stillWanted() ? send(typed, on) : undefined))
            .then(
                // A send that stopped because the sheet was closed (Cancel while it waited) ends here; one that's
                // waiting on the server ends in onFinish.
                () => !stillWanted() && done(),
                (e: unknown) => {
                    done();
                    if (stillWanted() || !(e instanceof Refused)) say(e instanceof Refused ? e.message : 'That didn’t work. Try again.');
                },
            );
    };

    // Focus goes back to the button that asked (when it's still there), not to the top of the page.
    const giveFocusBack = (e: Event) => {
        const el = opener.current;
        opener.current = null;
        if (el && el.isConnected) {
            e.preventDefault();
            el.focus();
        }
    };

    const field = ask?.field;
    const max = field?.maxLength;
    const fieldId = `${id}-field`;
    const choices = ask ? [{ label: ask.confirm, destructive: ask.destructive, send: ask.send }, ...(ask.more ?? [])] : [];
    const several = choices.length > 1;

    return (
        <ResponsiveSheet
            open={open}
            onOpenChange={(o) => !o && close()}
            title={ask?.title ?? ''}
            description={ask?.description}
            dirty={!!field && value.trim() !== '' && busy === null}
            discardNote="What you put in here is lost."
            closeOnBack
            backEntry={entry}
            onCloseAutoFocus={giveFocusBack}
        >
            {(field || problem) && (
                <SheetBody className="space-y-3">
                    {field && (
                        <div className="space-y-1.5">
                            <Label htmlFor={fieldId}>{field.label}</Label>
                            {field.kind === 'textarea' ? (
                                <Textarea
                                    ref={box}
                                    id={fieldId}
                                    rows={3}
                                    value={value}
                                    placeholder={field.placeholder}
                                    aria-invalid={!!fieldError}
                                    aria-describedby={fieldError ? `${fieldId}-error` : max ? `${fieldId}-count` : undefined}
                                    onChange={(e) => (setValue(e.target.value), setFieldError(null))}
                                />
                            ) : (
                                <Input
                                    ref={box}
                                    id={fieldId}
                                    type={field.kind}
                                    // The date picker's own icon shows in the dark too.
                                    className="h-11 dark:[color-scheme:dark]"
                                    value={value}
                                    placeholder={field.placeholder}
                                    min={field.min}
                                    max={field.max}
                                    aria-invalid={!!fieldError}
                                    aria-describedby={fieldError ? `${fieldId}-error` : undefined}
                                    onChange={(e) => (setValue(e.target.value), setFieldError(null))}
                                />
                            )}
                            {fieldError && (
                                <p id={`${fieldId}-error`} className="text-sm text-rose-700 dark:text-rose-400" role="alert">
                                    {fieldError}
                                </p>
                            )}
                            {/* Nothing typed or pasted is cut off: the count says when it's too long. */}
                            {max && field.kind !== 'date' && value.length > max * 0.8 && (
                                <p
                                    id={`${fieldId}-count`}
                                    className={cn('text-xs', value.length > max ? 'text-rose-700 dark:text-rose-400' : 'text-muted-foreground')}
                                >
                                    {value.length > max
                                        ? `${value.length - max} ${value.length - max === 1 ? 'character' : 'characters'} too many (${max} at most)`
                                        : `${max - value.length} ${max - value.length === 1 ? 'character' : 'characters'} left`}
                                </p>
                            )}
                        </div>
                    )}
                    {problem && (
                        <p className="text-sm text-rose-700 dark:text-rose-400" role="alert">
                            {problem}
                        </p>
                    )}
                </SheetBody>
            )}
            <SheetFooter className={cn('flex gap-2', several && 'flex-col')}>
                {choices.map((c, i) => (
                    <Button
                        key={c.label}
                        variant={c.destructive ? 'destructive' : i === 0 ? 'default' : 'outline'}
                        className={cn('min-h-11', several ? 'h-auto w-full py-2 whitespace-normal' : 'h-11 flex-1')}
                        disabled={busy !== null}
                        onClick={() => press(i, c.send)}
                    >
                        {busy === i && <Loader2 className="animate-spin" aria-hidden />}
                        {c.label}
                    </Button>
                ))}
                <Button variant="ghost" className={cn('h-11', several && 'w-full')} onClick={close}>
                    {ask?.cancel ?? 'Cancel'}
                </Button>
            </SheetFooter>
        </ResponsiveSheet>
    );
}
