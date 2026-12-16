import { Button } from '@/components/ui/button';
import { useIsMobile } from '@/hooks/use-mobile';
import { sheetEntry, type SheetEntry } from '@/lib/back-guard';
import { onToast, useBottomBar } from '@/lib/bottom-room';
import { cn } from '@/lib/utils';
import * as DialogPrimitive from '@radix-ui/react-dialog';
import { X } from 'lucide-react';
import { useEffect, useRef, useState, type MutableRefObject, type ReactNode } from 'react';

/**
 * A bottom sheet on a phone (most of the screen, a footer that stays put above the keyboard and the home bar, and a
 * close button big enough to hit) and a dialog on a larger screen. Once something in it is changed, a tap outside, Esc
 * or the close button asks before throwing the changes away.
 */
export function ResponsiveSheet({
    open,
    onOpenChange,
    title,
    description,
    dirty = false,
    onDiscard,
    children,
    wide = false,
    discardNote = 'What you changed here is lost.',
    closeOnBack = false,
    backEntry,
    onCloseAutoFocus,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    title: ReactNode;
    description?: ReactNode;
    /** Something has been changed in it: closing asks first. */
    dirty?: boolean;
    /** Closing with Discard: throw the changes away. */
    onDiscard?: () => void;
    children: ReactNode;
    wide?: boolean;
    /** What "Discard changes?" says is kept and lost. */
    discardNote?: string;
    /**
     * The phone's Back closes the sheet (asking first when something's changed) instead of leaving the page, as the
     * browser's own pop-ups did, also on the first page in a tab: the open sheet has its own entry in the history.
     */
    closeOnBack?: boolean;
    /** With closeOnBack: the sheet's history entry while it's open, for a sheet that sends (see lib/back-guard). */
    backEntry?: MutableRefObject<SheetEntry | null>;
    /** Where focus goes once it's closed (Radix's own event: preventDefault to put it somewhere yourself). */
    onCloseAutoFocus?: (e: Event) => void;
}) {
    const mobile = useIsMobile();
    const [asking, setAsking] = useState(false);
    const close = () => {
        if (dirty) setAsking(true);
        else onOpenChange(false);
    };
    const now = useRef({ dirty, asking, onOpenChange });
    now.current = { dirty, asking, onOpenChange };

    // Back closes it as Cancel would, and the page stays as it is (see lib/back-guard). With changes it asks first, and
    // the entry goes back on, so another Back goes back to editing (as Keep editing), never off the page. Back held
    // down to go further than the page: that page shows, and the sheet closes without asking.
    useEffect(() => {
        if (!open || !closeOnBack) return;
        const entry = sheetEntry((far) => {
            const { dirty: changed, asking: asked, onOpenChange: change } = now.current;
            if (far) {
                setAsking(false);
                change(false);
            } else if (asked) {
                setAsking(false);
                entry.again();
            } else if (changed) {
                setAsking(true);
                entry.again();
            } else change(false);
        });
        if (backEntry) backEntry.current = entry;
        return () => {
            entry.end();
            if (backEntry?.current === entry) backEntry.current = null;
        };
        // eslint-disable-next-line react-hooks/exhaustive-deps -- backEntry is a ref, read when the sheet opens
    }, [open, closeOnBack]);

    return (
        <DialogPrimitive.Root
            open={open}
            onOpenChange={(o) => {
                if (o) onOpenChange(true);
                else close();
            }}
        >
            <DialogPrimitive.Portal>
                <DialogPrimitive.Overlay className="data-[state=open]:animate-in data-[state=closed]:animate-out data-[state=closed]:fade-out-0 data-[state=open]:fade-in-0 fixed inset-0 z-50 bg-black/60" />
                <DialogPrimitive.Content
                    // Without a description, say so (Radix otherwise warns that one is missing).
                    {...(description ? {} : { 'aria-describedby': undefined })}
                    // Radix closes on a tap outside and on Esc: with changes, ask instead. A tap on a toast (its Undo,
                    // Dismiss) is the toast's, and leaves the sheet as it is.
                    onInteractOutside={(e) => {
                        if (onToast(e.target)) {
                            e.preventDefault();
                            return;
                        }
                        if (dirty) {
                            e.preventDefault();
                            setAsking(true);
                        }
                    }}
                    onCloseAutoFocus={onCloseAutoFocus}
                    onEscapeKeyDown={(e) => {
                        if (dirty) {
                            e.preventDefault();
                            setAsking(true);
                        }
                    }}
                    // A box the keyboard would cover is scrolled up into view once the keyboard is out.
                    onFocusCapture={(e) => {
                        const box = e.target as HTMLElement;
                        if (!mobile || !/^(INPUT|SELECT|TEXTAREA)$/.test(box.tagName)) return;
                        window.setTimeout(() => box.scrollIntoView({ block: 'center', behavior: 'smooth' }), 300);
                    }}
                    className={cn(
                        'bg-background fixed z-50 flex flex-col shadow-lg outline-none',
                        mobile
                            ? 'data-[state=open]:animate-in data-[state=closed]:animate-out data-[state=closed]:slide-out-to-bottom data-[state=open]:slide-in-from-bottom inset-x-0 bottom-0 max-h-[92dvh] rounded-t-2xl border-t'
                            : cn(
                                  'data-[state=open]:animate-in data-[state=closed]:animate-out data-[state=closed]:fade-out-0 data-[state=open]:fade-in-0 top-1/2 left-1/2 max-h-[90dvh] w-[calc(100%-2rem)] -translate-x-1/2 -translate-y-1/2 rounded-xl border',
                                  wide ? 'max-w-4xl' : 'max-w-2xl',
                              ),
                    )}
                >
                    <div className="flex items-start gap-2 border-b py-2 pr-2 pl-4">
                        <div className="min-w-0 flex-1 py-2">
                            <DialogPrimitive.Title className="text-lg leading-tight font-semibold [overflow-wrap:anywhere]">
                                {title}
                            </DialogPrimitive.Title>
                            {description && (
                                // A long file name or address quoted in it wraps, rather than widening the sheet.
                                <DialogPrimitive.Description className="text-muted-foreground mt-1 text-sm [overflow-wrap:anywhere]">
                                    {description}
                                </DialogPrimitive.Description>
                            )}
                        </div>
                        <button
                            type="button"
                            onClick={close}
                            className="hover:bg-muted focus-visible:ring-ring flex size-11 shrink-0 items-center justify-center rounded-full focus-visible:ring-2 focus-visible:outline-none"
                            aria-label="Close"
                        >
                            <X className="size-5" />
                        </button>
                    </div>
                    {children}
                    {asking && (
                        <div className="bg-background/80 absolute inset-0 z-10 flex items-end justify-center p-4 backdrop-blur-sm sm:items-center">
                            <div
                                role="alertdialog"
                                aria-label="Discard changes?"
                                className="bg-background w-full max-w-sm space-y-3 rounded-xl border p-4 shadow-lg"
                            >
                                <p className="font-medium">Discard changes?</p>
                                <p className="text-muted-foreground text-sm">{discardNote}</p>
                                <div className="flex gap-2">
                                    <Button className="h-11 flex-1" variant="outline" onClick={() => setAsking(false)} autoFocus>
                                        Keep editing
                                    </Button>
                                    <Button
                                        className="h-11 flex-1"
                                        variant="destructive"
                                        onClick={() => {
                                            setAsking(false);
                                            onDiscard?.();
                                            onOpenChange(false);
                                        }}
                                    >
                                        Discard
                                    </Button>
                                </div>
                            </div>
                        </div>
                    )}
                </DialogPrimitive.Content>
            </DialogPrimitive.Portal>
        </DialogPrimitive.Root>
    );
}

/** The part of the sheet that scrolls. */
export function SheetBody({ children, className }: { children: ReactNode; className?: string }) {
    return <div className={cn('min-h-0 flex-1 overflow-y-auto overscroll-contain px-4 py-4', className)}>{children}</div>;
}

/** The footer that stays at the bottom of the sheet, above the phone's home bar. A toast shows above it, never on it. */
export function SheetFooter({ children, className }: { children: ReactNode; className?: string }) {
    const bar = useBottomBar<HTMLDivElement>();
    return (
        <div ref={bar} data-bottom-bar className={cn('bg-background border-t px-4 pt-3 pb-[max(0.75rem,env(safe-area-inset-bottom))]', className)}>
            {children}
        </div>
    );
}
