import { type MonthEntry } from '@/components/calendar-pick/types';
import { cn } from '@/lib/utils';
import { type CalendarEntryFile, type CalendarReply } from '@/types/calendar';

/**
 * What Stage C adds to a calendar entry's sheet: chips under the title (maybe, your reply, from Gmail, which calendar),
 * the files attached to it and what became of each, and its history (collapsed).
 */

const REPLY: Record<CalendarReply, string> = {
    accepted: 'You said yes',
    tentative: 'You said maybe',
    declined: 'You said no',
    needsAction: 'You haven’t replied',
};

/** "14 Dec". */
const shortDay = (d: string) => new Date(d + 'T12:00:00').toLocaleDateString('en-GB', { day: 'numeric', month: 'short' });

function Chip({ children, grey = false }: { children: string; grey?: boolean }) {
    return (
        <span
            className={cn(
                'rounded-full px-2 py-0.5 text-xs',
                grey ? 'bg-muted text-muted-foreground' : 'bg-sky-100 text-sky-900 dark:bg-sky-900/50 dark:text-sky-100',
            )}
        >
            {children}
        </span>
    );
}

export function EntryChips({ e }: { e: MonthEntry }) {
    const chips: { words: string; grey?: boolean }[] = [];
    if (e.tentative) chips.push({ words: 'Maybe' });
    if (e.reply) chips.push({ words: REPLY[e.reply] });
    if (e.from_gmail) chips.push({ words: 'From Gmail: not a job', grey: true });
    if (e.calendar) chips.push({ words: e.calendar, grey: true });
    if (chips.length === 0) return null;

    return (
        <div className="-mt-1 flex flex-wrap gap-1.5">
            {chips.map((c) => (
                <Chip key={c.words} grey={c.grey}>
                    {c.words}
                </Chip>
            ))}
        </div>
    );
}

function fileWords(f: CalendarEntryFile): string {
    switch (f.status) {
        case 'fetched':
            return f.on_job ? 'On the job' : 'Kept, not on a job';
        case 'not_shared':
            return 'Not shared with you';
        case 'too_big':
            return 'Too big to fetch';
        case 'no_access':
            return 'Not allowed yet';
        case 'failed':
            return f.given_up ? 'Couldn’t fetch it' : 'Waiting';
        case 'skipped':
            return f.why === 'not_work' ? 'Not fetched (not a work entry)' : f.why === 'you' ? 'Not needed' : 'Not fetched';
        default:
            return 'Waiting';
    }
}

export function EntryFiles({ e }: { e: MonthEntry }) {
    if (!e.files?.length) return null;

    return (
        <div className="space-y-1 text-sm">
            <h4 className="font-medium">Files</h4>
            <ul className="space-y-1">
                {e.files.map((f, i) => (
                    <li key={`${f.title}-${i}`} className="flex flex-wrap justify-between gap-x-3">
                        <span className="min-w-0 break-words">{f.title}</span>
                        <span className={f.status === 'not_shared' ? 'text-amber-700 dark:text-amber-400' : 'text-muted-foreground'}>
                            {fileWords(f)}
                        </span>
                    </li>
                ))}
            </ul>
        </div>
    );
}

/** How the entry changed, newest first (up to 5): only when it has changed. */
export function EntryHistory({ e }: { e: MonthEntry }) {
    if (!e.history || e.history.length < 2) return null;

    return (
        <details className="text-sm">
            <summary className="text-muted-foreground flex min-h-10 cursor-pointer items-center">History</summary>
            <ul className="space-y-1">
                {e.history.map((v, i, all) => {
                    // Your reply only where it changed from the row before (older), so a reply-only change reads differently.
                    const older = all[i + 1];
                    const reply = older && v.reply && v.reply !== older.reply ? `, ${REPLY[v.reply].replace(/^You/, 'you')}` : '';
                    return (
                        <li key={i} className="break-words">
                            {v.cancelled
                                ? `Cancelled${v.seen ? ` (seen ${shortDay(v.seen)})` : ''}`
                                : `${v.seen ? `Seen ${shortDay(v.seen)}: ` : ''}${v.when ?? shortDay(v.date)}, “${v.summary ?? '(no title)'}”${reply}`}
                        </li>
                    );
                })}
            </ul>
        </details>
    );
}
