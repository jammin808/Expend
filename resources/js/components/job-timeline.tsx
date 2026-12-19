import { Money } from '@/components/money';
import { toast } from '@/components/toaster';
import { Button } from '@/components/ui/button';
import { Skeleton } from '@/components/ui/skeleton';
import { ToggleGroup, ToggleGroupItem } from '@/components/ui/toggle-group';
import { WhyPanel } from '@/components/why-panel';
import { afterFirstPage } from '@/lib/back-guard';
import { londonToday, money } from '@/lib/format';
import { hushVisit } from '@/lib/todo';
import { cn } from '@/lib/utils';
import { type JobTimeline, type TimelineAction, type TimelineRow } from '@/types/jobs';
import { Link, router } from '@inertiajs/react';
import {
    AlertTriangle,
    BedDouble,
    CalendarCheck,
    CalendarDays,
    Car,
    FileText,
    Mail,
    PoundSterling,
    Receipt,
    Search,
    Train,
    type LucideIcon,
} from 'lucide-react';
import { useEffect, useMemo, useRef, useState, type ReactNode } from 'react';

type Filter = 'all' | 'money' | 'files' | 'dates';

const FILTERS: { value: Filter; label: string; kinds: string[] }[] = [
    { value: 'all', label: 'All', kinds: [] },
    { value: 'money', label: 'Money', kinds: ['money', 'invoice', 'email', 'mileage'] },
    { value: 'files', label: 'Emails and files', kinds: ['document', 'mention', 'arrival', 'mail', 'po_request'] },
    { value: 'dates', label: 'Dates and travel', kinds: ['calendar', 'day', 'travel'] },
];

const WEEKDAYS = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

/** "Tue 3 Dec 2026" (or "Thu 17 Dec" without the year), worked out from the date itself: no time zone can move it. */
function dateWords(iso: string, withYear = true): string {
    const [y, m, d] = iso.split('-').map(Number);
    const weekday = WEEKDAYS[new Date(Date.UTC(y, m - 1, d)).getUTCDay()];
    return `${weekday} ${d} ${MONTHS[m - 1]}${withYear ? ` ${y}` : ''}`;
}

function iconFor(r: TimelineRow): LucideIcon {
    switch (r.kind) {
        case 'calendar':
            return r.state === 'linked' ? CalendarCheck : CalendarDays;
        case 'day':
            return CalendarDays;
        case 'document':
        case 'mention':
            return FileText;
        case 'travel':
            return r.sub === 'hotel' ? BedDouble : r.sub === 'car_hire' || r.sub === 'parking' || r.sub === 'taxi' ? Car : Train;
        case 'money':
            return PoundSterling;
        case 'invoice':
            return r.sub === 'paid' ? PoundSterling : r.sub === 'sent' ? Mail : Receipt;
        case 'email':
        case 'mail':
        case 'po_request':
            return Mail;
        case 'arrival':
            return r.sub === 'gmail' || r.sub === 'email' ? Mail : FileText;
        case 'mileage':
            return Car;
        case 'find':
            return Search;
        default:
            return AlertTriangle;
    }
}

/** A row's amount: money in or out as the job's lines show it (+ in green), else the amount as it is. */
function Amount({ r }: { r: TimelineRow }) {
    if (r.amount_minor === null) return null;
    if (r.signed) return <Money pence={r.amount_minor} currency={r.currency ?? 'GBP'} className="shrink-0 text-sm" />;
    return <span className="shrink-0 text-sm whitespace-nowrap tabular-nums">{money(r.amount_minor, r.currency ?? 'GBP')}</span>;
}

/**
 * The job page's Timeline tab (Jobs\JobTimeline, docs/mail-and-calendar.md §2G): what's expected but missing, then
 * everything linked to the job by date, oldest first, with a Today line. It's asked for only when the tab opens (a
 * reload of the page's 'timeline'), and asked again after each press here. Every button is an existing one: Link,
 * Not this job, Decide (the item drawer) and the to-do list's own presses, each with its fingerprint.
 */
export function JobTimelineTab({
    jobId,
    timeline,
    onDrawer,
    onDetails,
}: {
    jobId: number;
    /** The page's 'timeline': there only once it has been asked for. */
    timeline: JobTimeline | undefined;
    onDrawer: (target: { source: 'bank' | 'manual'; id: number }) => void;
    /** Go to the Details tab, at this place on it. */
    onDetails: (anchor?: string) => void;
}) {
    // The last timeline that came: a press brings the page back without it, until it's asked for again.
    const [data, setData] = useState<JobTimeline | null>(timeline ?? null);
    const [failed, setFailed] = useState(false);
    const [busy, setBusy] = useState<string | null>(null);
    const [filter, setFilter] = useState<Filter>('all');
    const live = useRef(true);

    useEffect(() => {
        if (timeline) {
            setData(timeline);
            setFailed(false);
        }
    }, [timeline]);

    const load = () => {
        setFailed(false);
        let came = false;
        // A lost connection or an answer that isn't a page is said here ("Couldn't load the timeline"), not by Inertia.
        const hush = hushVisit();
        // Asked for at this tab's own address, which it keeps (a press that came back as the page again, an Undo on a
        // toast say, landed on the address the server gave, without #timeline).
        router.visit(window.location.pathname + window.location.search + '#timeline', {
            only: ['timeline'],
            async: true,
            replace: true,
            preserveState: true,
            preserveScroll: true,
            headers: { 'Cache-Control': 'no-cache' },
            onSuccess: (page) => {
                came = !!(page.props as { timeline?: JobTimeline }).timeline;
            },
            onFinish: () => {
                hush.stop();
                if (!came && live.current) setFailed(true);
            },
        });
    };

    // Asked for each time the tab opens: what's shown from before stays until the new one comes. On a page opened at
    // #timeline, once Inertia has its first page (it can't be asked anything before). And asked again whenever this job's
    // page comes back without it: after a press here, on a toast (Undo) or in the item drawer.
    useEffect(() => {
        live.current = true;
        const stop = afterFirstPage(() => live.current && load());
        const off = router.on('success', (e) => {
            const page = e.detail.page;
            const props = page.props as { job?: { id?: number }; timeline?: JobTimeline };
            if (live.current && page.component === 'jobs/show' && props.job?.id === jobId && !props.timeline) load();
        });
        return () => {
            live.current = false;
            stop();
            off();
        };
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    // A press: the existing endpoint, kept on this address (#timeline) and this tab; the toast says what happened,
    // and the page that comes back has the timeline asked for again (above).
    const press = (key: string, url: string, body: Record<string, string | number | null>) => {
        let answered = false;
        const hush = hushVisit();
        setBusy(key);
        router.post(url, body, {
            preserveUrl: true,
            preserveState: true,
            preserveScroll: true,
            onSuccess: () => {
                answered = true;
            },
            onError: (errors) => {
                answered = true;
                toast(Object.values(errors)[0] || 'That wasn’t accepted, so nothing was done.', 'error');
            },
            onFinish: (visit) => {
                hush.stop();
                if (!answered && !visit.cancelled && !visit.interrupted) toast(hush.words(), 'error');
                setBusy(null);
            },
        });
    };

    const act = (r: TimelineRow, a: TimelineAction) => {
        const key = `${r.key}:${a.kind}`;
        switch (a.kind) {
            // Each says the job it saw the item on (none), so one put on another job since is refused, not moved.
            case 'link_calendar':
                return press(key, `/jobs/${jobId}/links`, { type: 'calendar', key: a.key, date: a.date, action: 'link', seen_job_id: a.seen_job_id });
            case 'link_travel':
                return press(key, `/jobs/${jobId}/links`, { type: 'travel', id: a.id, action: 'link', seen_job_id: a.seen_job_id });
            case 'find_accept':
                return press(key, `/job-finds/${a.id}/accept`, {});
            case 'find_reject':
                return press(key, `/job-finds/${a.id}/reject`, {});
            case 'find_decide':
                return onDrawer({ source: 'bank', id: a.id });
            case 'todo':
                return press(key, `/todo/${a.code}/${encodeURIComponent(a.id)}`, a.fp ? { fp: a.fp } : {});
            case 'open':
                if (a.href) return router.visit(a.href);
                return onDetails(a.anchor);
        }
    };

    const today = londonToday() || data?.today || '';
    const shown = useMemo(() => {
        const kinds = FILTERS.find((f) => f.value === filter)?.kinds ?? [];
        return (data?.rows ?? []).filter((r) => kinds.length === 0 || kinds.includes(r.kind) || r.state === 'possible');
    }, [data, filter]);
    const days = useMemo(() => {
        const out: [string, TimelineRow[]][] = [];
        for (const r of shown) {
            const last = out[out.length - 1];
            if (last && last[0] === r.date) last[1].push(r);
            else out.push([r.date, [r]]);
        }
        return out;
    }, [shown]);

    if (!data) {
        if (failed) return <LoadFailed onRetry={load} />;
        return (
            <div className="space-y-3" aria-busy="true" aria-label="Loading the timeline">
                {[0, 1, 2].map((i) => (
                    <div key={i} className="flex min-h-14 items-center gap-3 rounded-xl border p-3">
                        <Skeleton className="size-5 shrink-0 rounded-full" />
                        <div className="flex-1 space-y-2">
                            <Skeleton className="h-4 w-2/3" />
                            <Skeleton className="h-3 w-1/3" />
                        </div>
                    </div>
                ))}
            </div>
        );
    }

    const amber = data.missing.some((m) => m.state === 'missing' && m.level !== 'grey');
    // Where the Today line goes: as the header of today's rows, else before the first day still to come (or last).
    const future = days.findIndex(([d]) => d > today);
    const todayLine = (
        <li key="today" className="flex items-center gap-2 py-1 text-xs font-medium text-sky-700 dark:text-sky-300" aria-label="Today">
            <span className="h-px flex-1 bg-sky-300 dark:bg-sky-800" />
            Today, {dateWords(today, false)}
            <span className="h-px flex-1 bg-sky-300 dark:bg-sky-800" />
        </li>
    );
    const hasToday = days.some(([d]) => d === today);

    return (
        <div className="space-y-4">
            {failed && <LoadFailed onRetry={load} small />}

            {data.missing.length > 0 && (
                <section
                    aria-label="Expected but missing"
                    className={cn(
                        'space-y-2 rounded-xl border p-3',
                        amber ? 'border-amber-300 bg-amber-50 dark:border-amber-800 dark:bg-amber-950/30' : 'bg-muted/30',
                    )}
                >
                    <h2 className="flex items-center gap-2 font-semibold">
                        <AlertTriangle className={cn('size-4', amber ? 'text-amber-600' : 'text-muted-foreground')} aria-hidden />
                        Expected but missing
                    </h2>
                    <ul className="space-y-2">
                        {data.missing.map((m) => (
                            <MissingRow key={m.key} r={m} busy={busy} onAct={act} />
                        ))}
                    </ul>
                </section>
            )}

            <ToggleGroup
                type="single"
                value={filter}
                onValueChange={(v) => v && setFilter(v as Filter)}
                className="flex-wrap justify-start gap-2"
                aria-label="Show"
            >
                {FILTERS.map((f) => (
                    <ToggleGroupItem
                        key={f.value}
                        value={f.value}
                        variant="outline"
                        className="data-[state=on]:bg-foreground data-[state=on]:text-background min-h-11 rounded-full px-4"
                    >
                        {f.label}
                    </ToggleGroupItem>
                ))}
            </ToggleGroup>

            {data.cut > 0 && (
                <p className="text-muted-foreground text-sm">
                    {data.cut === 1 ? '1 older entry isn’t shown here.' : `${data.cut} older entries aren’t shown here.`} The Details tab has
                    everything.
                </p>
            )}

            {data.rows.length === 0 ? (
                <p className="text-muted-foreground rounded-xl border p-4 text-sm">
                    Nothing dated for this job yet. Link its PO, calendar entries or payments and they’ll show here.
                </p>
            ) : shown.length === 0 ? (
                <p className="text-muted-foreground rounded-xl border p-4 text-sm">Nothing of this sort for this job yet.</p>
            ) : (
                <ol className="space-y-1">
                    {days.map(([date, rows], i) => (
                        <DayGroup
                            key={date}
                            before={!hasToday && i === future ? todayLine : null}
                            heading={date === today ? `Today, ${dateWords(date, false)}` : dateWords(date)}
                            isToday={date === today}
                        >
                            {rows.map((r) => (
                                <Row key={r.key} r={r} busy={busy} onAct={act} onDrawer={onDrawer} onDetails={onDetails} />
                            ))}
                        </DayGroup>
                    ))}
                    {!hasToday && future === -1 && today && todayLine}
                </ol>
            )}
        </div>
    );
}

function LoadFailed({ onRetry, small = false }: { onRetry: () => void; small?: boolean }) {
    return (
        <div className={cn('flex flex-wrap items-center gap-3 rounded-xl border text-sm', small ? 'p-2 pl-3' : 'p-4')} role="alert">
            <p className="min-w-0 flex-1">Couldn’t load the timeline.</p>
            <Button variant="outline" className="h-11" onClick={onRetry}>
                Try again
            </Button>
        </div>
    );
}

function DayGroup({ heading, isToday, before, children }: { heading: string; isToday: boolean; before: ReactNode; children: ReactNode }) {
    return (
        <>
            {before}
            <li>
                <h3
                    className={cn(
                        'bg-background/95 supports-[backdrop-filter]:bg-background/85 sticky top-0 z-10 py-2 text-sm font-medium backdrop-blur',
                        isToday && 'text-sky-700 dark:text-sky-300',
                    )}
                >
                    {heading}
                </h3>
                <ul className="space-y-2 pb-2">{children}</ul>
            </li>
        </>
    );
}

function Actions({ r, busy, onAct }: { r: TimelineRow; busy: string | null; onAct: (r: TimelineRow, a: TimelineAction) => void }) {
    if (r.actions.length === 0) return null;
    return (
        <div className="flex flex-wrap gap-2">
            {r.actions.map((a, i) => (
                <Button
                    key={a.kind + i}
                    size="sm"
                    variant={i === 0 ? 'outline' : 'ghost'}
                    className="h-11 min-w-10"
                    disabled={busy !== null}
                    onClick={() => onAct(r, a)}
                >
                    {a.label}
                </Button>
            ))}
        </div>
    );
}

function MissingRow({ r, busy, onAct }: { r: TimelineRow; busy: string | null; onAct: (r: TimelineRow, a: TimelineAction) => void }) {
    const grey = r.state === 'snoozed' || r.level === 'grey';
    return (
        <li
            className={cn('space-y-2 rounded-lg border p-3', grey ? 'bg-background/60 text-muted-foreground' : 'bg-background dark:bg-background/40')}
        >
            <div className="flex min-h-11 items-start gap-3">
                <AlertTriangle className={cn('mt-0.5 size-4 shrink-0', grey ? 'text-muted-foreground' : 'text-amber-600')} aria-hidden />
                <span className="min-w-0 flex-1">
                    <span className={cn('block text-sm break-words', !grey && 'font-medium')}>{r.title}</span>
                    {r.detail && <span className="text-muted-foreground block text-xs break-words">{r.detail}</span>}
                    {r.by && <span className="text-muted-foreground block text-xs">{r.by}</span>}
                </span>
                <Amount r={r} />
            </div>
            <Actions r={r} busy={busy} onAct={onAct} />
        </li>
    );
}

function Row({
    r,
    busy,
    onAct,
    onDrawer,
    onDetails,
}: {
    r: TimelineRow;
    busy: string | null;
    onAct: (r: TimelineRow, a: TimelineAction) => void;
    onDrawer: (target: { source: 'bank' | 'manual'; id: number }) => void;
    onDetails: (anchor?: string) => void;
}) {
    const Icon = iconFor(r);
    const possible = r.state === 'possible';
    // Calendar entries and the job's days say their times in their detail already.
    const time = r.time && r.kind !== 'calendar' && r.kind !== 'day' ? r.time : null;
    const body = (
        <>
            <Icon className="text-muted-foreground mt-0.5 size-4 shrink-0" aria-hidden />
            <span className="min-w-0 flex-1">
                <span className="flex min-w-0 items-center gap-2">
                    <span className="truncate text-sm">{r.title}</span>
                    {possible && (
                        <span className="shrink-0 rounded-full bg-amber-100 px-2 py-0.5 text-xs text-amber-900 dark:bg-amber-950 dark:text-amber-300">
                            Possible
                        </span>
                    )}
                </span>
                {r.detail && <span className="text-muted-foreground block truncate text-xs">{r.detail}</span>}
                {(time || r.by) && (
                    <span className="text-muted-foreground block text-xs">
                        {time}
                        {time && r.by ? ' · ' : ''}
                        {r.by}
                    </span>
                )}
            </span>
            <Amount r={r} />
        </>
    );
    const rowClass = 'hover:bg-muted/40 flex min-h-11 w-full items-start gap-3 rounded-xl p-3 text-left';
    const open = r.open;

    return (
        <li className={cn('rounded-xl border', possible && 'border-dashed')}>
            {open?.href ? (
                <Link href={open.href} className={rowClass}>
                    {body}
                </Link>
            ) : open?.drawer ? (
                <button type="button" className={rowClass} onClick={() => onDrawer(open.drawer!)}>
                    {body}
                </button>
            ) : open?.tab ? (
                <button type="button" className={rowClass} onClick={() => onDetails(open.anchor)}>
                    {body}
                </button>
            ) : (
                <div className="flex min-h-11 items-start gap-3 p-3">{body}</div>
            )}
            {(r.why || r.actions.length > 0) && (
                <div className="space-y-1 px-3 pb-2">
                    {r.why && <WhyPanel refId={r.why} />}
                    <Actions r={r} busy={busy} onAct={onAct} />
                </div>
            )}
        </li>
    );
}
