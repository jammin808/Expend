/**
 * The phone's Back while a sheet is open closes the sheet instead of leaving the page. Listeners on window run in the
 * order they were added, whatever their phase, so this one has to be added before Inertia's own (which would load the
 * page before): app.tsx imports this module ahead of createInertiaApp. A sheet adds what Back does with onBack; the
 * latest one opened answers. The history is moved forward again at once, and Inertia hears neither move.
 */
type Closer = () => void;

const closers: Closer[] = [];
let swallow = 0;

if (typeof window !== 'undefined') {
    window.addEventListener(
        'popstate',
        (e) => {
            if (swallow > 0) {
                swallow--;
                e.stopImmediatePropagation();
                return;
            }
            const close = closers[closers.length - 1];
            if (!close) return;
            e.stopImmediatePropagation();
            swallow++;
            window.history.go(1);
            close();
        },
        true,
    );
}

/** While it's on, Back calls close (and stays on the page). Returns the off switch. */
export function onBack(close: Closer): () => void {
    closers.push(close);
    return () => {
        const i = closers.lastIndexOf(close);
        if (i >= 0) closers.splice(i, 1);
    };
}
