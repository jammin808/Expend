import { useCallback, useEffect, useRef, useSyncExternalStore } from 'react';

/**
 * What's held along the bottom of a phone screen: the round + button, a page's sticky bottom bar (the job's next
 * step, the invoice's Issue…, the calendar's picked days), a sheet's footer. Each says it's there (useBottomBar), and
 * the toaster sits just above the highest one on screen (the CSS variable --bottom-room on <html>), so a toast never
 * covers them and they never cover a toast. A bar with no room for the + button in its corner (the calendar's pick
 * bar) hides the + button while it's there (usePlusHidden).
 */

const bars = new Map<HTMLElement, boolean>();
const listeners = new Set<() => void>();
let hiding = 0;
let frame = 0;
let watching = false;
let sizes: ResizeObserver | null = null;

function measure() {
    frame = 0;
    const h = window.innerHeight;
    let top = h;
    bars.forEach((_, el) => {
        const r = el.getBoundingClientRect();
        // On screen and in its lower part: a bar resting higher up (the end of a short page) isn't where a toast goes.
        if (r.height > 0 && r.bottom > 0 && r.top < h && r.top > h * 0.4) top = Math.min(top, r.top);
    });
    document.documentElement.style.setProperty('--bottom-room', `${Math.max(0, Math.ceil(h - top))}px`);
}

function schedule() {
    if (!frame) frame = window.requestAnimationFrame(measure);
}

/** A bar moves when the page scrolls, the screen turns, or a sheet slides in: measure again then. */
function watch() {
    if (watching) return;
    watching = true;
    window.addEventListener('scroll', schedule, { capture: true, passive: true });
    window.addEventListener('resize', schedule, { passive: true });
    document.addEventListener('animationend', schedule, true);
    document.addEventListener('transitionend', schedule, true);
    if (typeof ResizeObserver !== 'undefined') sizes = new ResizeObserver(schedule);
}

const tell = () => listeners.forEach((l) => l());

function add(el: HTMLElement, hidesPlus: boolean) {
    watch();
    bars.set(el, hidesPlus);
    sizes?.observe(el);
    if (hidesPlus) {
        hiding++;
        tell();
    }
    measure();
}

function remove(el: HTMLElement) {
    const hidesPlus = bars.get(el);
    if (hidesPlus === undefined) return;
    bars.delete(el);
    sizes?.unobserve(el);
    if (hidesPlus) {
        hiding--;
        tell();
    }
    schedule();
}

/**
 * Put on whatever is held along the bottom of the screen (as its ref). With hidesPlus, the round + button hides while
 * it's there; without, the bar keeps the bottom-right corner free for the + button (pr-[88px] on a phone).
 */
export function useBottomBar<T extends HTMLElement>(hidesPlus = false) {
    const current = useRef<T | null>(null);
    return useCallback(
        (el: T | null) => {
            if (current.current) remove(current.current);
            current.current = el;
            if (el) add(el, hidesPlus);
        },
        [hidesPlus],
    );
}

/** Whether a bar that needs the + button's corner is on the page now. */
export function usePlusHidden(): boolean {
    return useSyncExternalStore(
        (l) => {
            listeners.add(l);
            return () => {
                listeners.delete(l);
            };
        },
        () => hiding > 0,
        () => false,
    );
}

// How many plain dialogs (centred, their buttons anywhere on the screen) are open: while one is, a phone's toasts show at
// the top, clear of its buttons.
let raised = 0;

/** Whether a tap landed on a toast (they sit above sheets and dialogs, and their buttons are theirs). */
export function onToast(target: EventTarget | null): boolean {
    return target instanceof Element && target.closest('[data-toaster]') !== null;
}

/** For a plain dialog while it's open: toasts move to the top of a phone's screen, so they never cover its buttons. */
export function useToastsAtTop(on = true) {
    useEffect(() => {
        if (!on) return;
        raised++;
        tell();
        return () => {
            raised--;
            tell();
        };
    }, [on]);
}

/** Whether toasts show at the top of a phone's screen now (a plain dialog is open). */
export function useToastsUp(): boolean {
    return useSyncExternalStore(
        (l) => {
            listeners.add(l);
            return () => {
                listeners.delete(l);
            };
        },
        () => raised > 0,
        () => false,
    );
}

// How tall the toasts at the bottom of a phone's screen are now (0 when none show there): the page gets as much room
// again at its end (ToastRoom, under the page), so its last button can be scrolled clear of a toast.
let toastRoom = 0;

/** For the toaster: the height of the toasts it shows at the bottom of a phone's screen (0 when none). */
export function setToastRoom(px: number) {
    if (px === toastRoom) return;
    toastRoom = px;
    tell();
}

/** The room the page wants at its end for the toasts showing now. */
export function useToastRoom(): number {
    return useSyncExternalStore(
        (l) => {
            listeners.add(l);
            return () => {
                listeners.delete(l);
            };
        },
        () => toastRoom,
        () => 0,
    );
}
