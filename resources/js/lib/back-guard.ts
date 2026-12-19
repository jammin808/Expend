import { router } from '@inertiajs/react';

/**
 * The phone's Back while a sheet is open closes the sheet instead of leaving the page, also on a page opened by a full
 * load (the first page in a tab, or one reached from the Add expense screen). An open sheet puts one entry of its own
 * on the browser's history, a copy of the page's, so Back always has something to take off: the sheet then closes and
 * the page stays as it is. Listeners on window run in the order they were added, whatever their phase, so this one has
 * to be added before Inertia's own (which would load the page again from the entry): app.tsx imports this module ahead
 * of createInertiaApp, and Inertia never hears the Back that closed a sheet.
 *
 * The entry stays on while the sheet's press is on its way to Expend, so Back then still only closes the sheet (the
 * answer shows on the page, as a toast); the answer takes the entry's place (Inertia's replace), so an answer that goes
 * to another page never leaves a copy of this one under it. The page's own entry is marked as the one under the sheet:
 * Back further than that (held down for the list of pages) closes the sheet and goes there. A copy left ahead of the
 * page once a sheet has closed is stepped over, whichever way it's reached.
 */

type State = { __sheet?: string; __under?: string } & Record<string, unknown>;

type Entry = {
    /** Back took the sheet's entry off: close the sheet. far: Back went past the page under it, which no longer shows. */
    back: (far: boolean) => void;
    /** Its entry is the one showing now. */
    on: boolean;
    /** The address it was put on at (the page's own). */
    href: string;
    /** The browser wouldn't take the entry: Back is undone with go(1) instead, as before (only within the app's own history). */
    fallback: boolean;
    /** Its mark: on its own entry (__sheet) and on the page's entry under it (__under). */
    id: string;
};

const entries: Entry[] = [];

/** Moves through the history made by this module itself (taking an entry off, the go(1) fallback): nobody else hears them. */
const quiet: { done: () => void }[] = [];

let serial = 0;

/** Inertia has put its first page on the history (its navigate): until then it may still write over what's there. */
let shown = false;
const waiting: (() => void)[] = [];

/**
 * Runs once Inertia has put its first page on the history, at once if it has: a sheet that opens as the page arrives
 * waits for this, or Inertia's own first entry (written after the page's first effects) would land on top of the
 * sheet's, so Back wouldn't close it. Returns a way to stop waiting.
 */
export function afterFirstPage(run: () => void): () => void {
    if (shown) {
        run();
        return () => {};
    }
    waiting.push(run);
    return () => {
        const i = waiting.indexOf(run);
        if (i >= 0) waiting.splice(i, 1);
    };
}

/** The address showing, as last seen: a copy of it reached from the same address was reached by Forward. */
let here = typeof window !== 'undefined' ? window.location.href : '';

function quietly(move: () => void): Promise<void> {
    return new Promise((resolve) => {
        const wait = {
            done: () => {
                clearTimeout(timer);
                resolve();
            },
        };
        // The move always comes back within a moment; if it never does, stop waiting for it.
        const timer = setTimeout(() => {
            const i = quiet.indexOf(wait);
            if (i >= 0) quiet.splice(i, 1);
            resolve();
        }, 600);
        quiet.push(wait);
        move();
    });
}

/** The page's own entry is showing again: give it the page as it is now (a refusal's message gone, newer details). */
function refresh() {
    router.replace({ preserveScroll: true, preserveState: true, deferredProps: undefined } as Parameters<typeof router.replace>[0]);
}

/** The same page, whatever its #part. */
function sameAddress(a: string, b: string): boolean {
    try {
        const x = new URL(a, window.location.href);
        const y = new URL(b, window.location.href);
        return x.origin === y.origin && x.pathname === y.pathname && x.search === y.search;
    } catch {
        return a.split('#')[0] === b.split('#')[0];
    }
}

/** The entry's state with no sheet's marks on it (the page's own). */
function pageState(): State {
    // eslint-disable-next-line @typescript-eslint/no-unused-vars -- taken off, the rest kept
    const { __sheet, __under, ...page } = (window.history.state ?? {}) as State;
    return page;
}

if (typeof window !== 'undefined') {
    window.addEventListener(
        'popstate',
        (e) => {
            const from = here;
            here = window.location.href;
            const mine = quiet.shift();
            if (mine) {
                e.stopImmediatePropagation();
                mine.done();
                return;
            }
            const state = (e.state ?? null) as State | null;
            const top = entries[entries.length - 1];
            if (top?.on) {
                top.on = false;
                if (state?.__under === top.id) {
                    // Back took the sheet's entry off: the page's own is showing, as it was.
                    e.stopImmediatePropagation();
                    refresh();
                    top.back(false);
                } else {
                    // Further back than the page under it (Back held down): the sheet closes, and Inertia shows that page.
                    top.back(true);
                }
                return;
            }
            if (top?.fallback) {
                e.stopImmediatePropagation();
                void quietly(() => window.history.go(1));
                top.back(false);
                return;
            }
            if (state?.__sheet !== undefined) {
                // A copy of a page, left by a sheet that has closed: stepped over. Reached by Forward from the page it
                // copies, the page stays (Forward did nothing); by Back from a page after it, on to the page it copies.
                e.stopImmediatePropagation();
                if (sameAddress(from, here)) void quietly(() => window.history.back());
                else window.history.back();
                return;
            }
            // Its entry is already off (taken off before the page is left for the Add expense screen): Back goes back as
            // usual, and the sheet closes.
            top?.back(true);
        },
        true,
    );
    // Another page was put over the sheet's entry (a link on a toast): that entry is no longer the one showing.
    router.on('navigate', (e) => {
        here = window.location.href || e.detail.page.url;
        entries.forEach((x) => (x.on = false));
    });
    // Inertia's first page is on the history: a sheet waiting to open as the page arrived opens now (afterFirstPage).
    router.on('navigate', () => {
        shown = true;
        waiting.splice(0).forEach((run) => run());
    });
    // An answer that took an entry's place (another page, without a navigate) moves the address too.
    router.on('success', () => {
        here = window.location.href;
    });
}

export type SheetEntry = {
    /**
     * Take the entry off before the page is left for one outside the app (the Add expense screen, a full page load),
     * so Back from there comes back to the page, not to a copy of it. Resolves once it's off.
     */
    leave: () => Promise<void>;
    /** Put it back on: the sheet stays open (Back asked "Discard changes?"). */
    again: () => void;
    /**
     * A press is about to be sent: whether its answer should take the entry's place (it's on and showing), so an
     * answer that goes to another page leaves no copy of this one under it.
     */
    answerReplaces: () => boolean;
    /** The sheet has closed: take its entry off if it's still the one showing, and stop listening for Back. */
    end: () => void;
};

/** While a sheet is open: an entry on the history that Back takes off, calling back (and the page stays). */
export function sheetEntry(back: (far: boolean) => void): SheetEntry {
    const entry: Entry = { back, on: false, href: '', fallback: false, id: `${Date.now().toString(36)}.${++serial}` };
    entries.push(entry);
    const put = () => {
        if (entry.on || !entries.includes(entry)) return;
        try {
            const page = pageState();
            // The page's own entry is the one under this sheet: Back to it closes the sheet, Back past it doesn't.
            window.history.replaceState({ ...page, __under: entry.id }, '');
            // A copy of the page's own entry (Inertia's state with it), so it does no harm if it's ever reached.
            window.history.pushState({ ...page, __sheet: entry.id }, '', window.location.href);
            entry.on = true;
            entry.fallback = false;
            entry.href = window.location.href;
            here = window.location.href;
        } catch {
            entry.fallback = true;
        }
    };
    const showing = () => entry.on && entries[entries.length - 1] === entry && sameAddress(entry.href, window.location.href);
    const off = (): Promise<void> => {
        const was = showing();
        entry.on = false;
        if (!was) return Promise.resolve();
        try {
            // What's left ahead of the page once it's off (this entry, or the page an answer put in its place) is
            // marked as a sheet's copy, so it's stepped over if it's ever reached.
            window.history.replaceState({ ...pageState(), __sheet: entry.id }, '');
        } catch {
            // Not marked: Forward may land on a copy of the page.
        }
        return quietly(() => window.history.back()).then(refresh);
    };
    put();
    return {
        leave: off,
        again: put,
        answerReplaces: () => {
            if (!showing()) return false;
            try {
                // Marked again, in case the page wrote over it meanwhile (Inertia keeps the scroll position there).
                window.history.replaceState({ ...pageState(), __sheet: entry.id }, '');
            } catch {
                // Still answered in its place.
            }
            return true;
        },
        end: () => {
            void off();
            const i = entries.lastIndexOf(entry);
            if (i >= 0) entries.splice(i, 1);
        },
    };
}
