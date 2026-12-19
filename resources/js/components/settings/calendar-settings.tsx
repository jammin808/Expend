import { askFirst } from '@/components/confirm-sheet';
import HeadingSmall from '@/components/heading-small';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { type CalendarSettings as Calendar } from '@/types/calendar';
import { router, useForm } from '@inertiajs/react';
import { useState } from 'react';

const red = 'text-rose-700 dark:text-rose-400';

/**
 * Settings › Integrations › Calendar (#calendar): how Expend reads your calendar, Sync now, the calendars it reads
 * (saved on tap), files on calendar entries, Expend's own calendar in Google (switch, words, Remove after a sheet) and
 * the secret address, kept as the fallback.
 */
export default function CalendarSettings({ calendar }: { calendar: Calendar }) {
    const [syncing, setSyncing] = useState(false);

    return (
        <section id="calendar" className="scroll-mt-20 space-y-5">
            <HeadingSmall title="Calendar" description={calendar.first_line} />

            <div className="flex flex-wrap items-center gap-3 text-sm">
                {calendar.trouble ? (
                    <p className={red}>{calendar.trouble}</p>
                ) : (
                    <p className="text-muted-foreground">
                        {calendar.entries.toLocaleString('en-GB')} {calendar.entries === 1 ? 'entry' : 'entries'}
                        {calendar.checked ? ` · checked ${calendar.checked}` : ''}
                    </p>
                )}
                <Button
                    type="button"
                    variant="outline"
                    className="h-10"
                    disabled={calendar.mode === 'off' || syncing}
                    onClick={() =>
                        router.post(
                            '/settings/calendar/sync',
                            {},
                            { preserveScroll: true, onStart: () => setSyncing(true), onFinish: () => setSyncing(false) },
                        )
                    }
                >
                    {syncing ? 'Checking…' : 'Sync now'}
                </Button>
            </div>

            {calendar.mode === 'api' && <CalendarsRead calendar={calendar} />}

            <div className="space-y-1 text-sm">
                <h4 className="font-medium">Files on calendar entries</h4>
                {calendar.files.allowed ? (
                    <>
                        <p className="text-muted-foreground">
                            {calendar.files.fetched} fetched · {calendar.files.not_shared} not shared with you
                        </p>
                        {calendar.files.error && <p className={red}>{calendar.files.error}</p>}
                    </>
                ) : (
                    <p className="text-muted-foreground">
                        {calendar.configured
                            ? `Not allowed yet: press ${calendar.button} to fetch call sheets.`
                            : 'Not allowed yet: set up the Google sign-in under Gmail first.'}
                    </p>
                )}
            </div>

            <OwnCalendar own={calendar.own} button={calendar.button} />

            <SecretAddress saved={calendar.feed_saved} />
        </section>
    );
}

/** The calendars Expend reads: one row each, saved on tap. */
function CalendarsRead({ calendar }: { calendar: Calendar }) {
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);
    if (!calendar.can_list) {
        return (
            <p className="text-muted-foreground text-sm">Expend reads your main calendar. To choose others, allow “See which calendars you have”.</p>
        );
    }
    if (calendar.sources.length === 0) return null;
    const ticked = calendar.sources.filter((s) => s.selected).map((s) => s.id);
    const save = (id: number, on: boolean) => {
        setBusy(true);
        setError(null);
        router.put(
            '/settings/calendar/calendars',
            { selected: on ? [...ticked, id] : ticked.filter((t) => t !== id) },
            {
                preserveScroll: true,
                onError: (errors) => setError(Object.values(errors)[0] ?? 'That didn’t save. Try again.'),
                onFinish: () => setBusy(false),
            },
        );
    };

    return (
        <div className="space-y-1 text-sm">
            <h4 className="font-medium">Calendars Expend reads</h4>
            <ul>
                {calendar.sources.map((s) => (
                    <li key={s.id}>
                        <label className="flex min-h-10 items-center gap-2">
                            <Checkbox checked={s.selected} disabled={busy} onCheckedChange={(v) => save(s.id, !!v)} />
                            <span className="min-w-0 break-words">
                                {s.name}
                                {s.primary ? ' (main)' : ''}
                                {s.read_only && <span className="text-muted-foreground block text-xs">You can only read this one</span>}
                            </span>
                        </label>
                    </li>
                ))}
            </ul>
            {error && <p className={red}>{error}</p>}
        </div>
    );
}

/** Expend's own calendar in Google: the switch (saved on tap), how it's going, and removing it after a sheet. */
function OwnCalendar({ own, button }: { own: Calendar['own']; button: string }) {
    const [busy, setBusy] = useState(false);
    // Red only when writing went wrong; not yet allowed (deploy day, before Reconnect Google) stays quiet.
    const trouble = own.on && own.allowed && !own.ok;

    return (
        <div className="space-y-1 text-sm">
            <h4 className="font-medium">Expend’s own calendar</h4>
            <label className="flex min-h-10 items-center gap-2">
                <Checkbox
                    checked={own.on}
                    disabled={busy}
                    onCheckedChange={(v) => {
                        setBusy(true);
                        router.put(
                            '/settings/integrations/calendar',
                            { own_calendar_on: !!v },
                            { preserveScroll: true, onFinish: () => setBusy(false) },
                        );
                    }}
                />
                <span>Show your jobs, bills, invoice due dates and tax dates in an “Expend” calendar in Google. No amounts.</span>
            </label>
            <p className={trouble ? red : 'text-muted-foreground'}>{own.words}</p>
            {own.exists && !own.connected && (
                <p className="text-muted-foreground">
                    Expend isn’t connected to Google, so the “Expend” calendar stays there as it is. To remove it, press {button} first, or delete it
                    in Google Calendar yourself.
                </p>
            )}
            {own.exists && own.connected && (
                <Button
                    type="button"
                    variant="outline"
                    className="h-auto min-h-10 whitespace-normal"
                    onClick={() =>
                        askFirst({
                            title: 'Remove the Expend calendar?',
                            description:
                                'This deletes the “Expend” calendar and everything in it from your Google account. Your own calendars aren’t touched. You can turn it back on later.',
                            confirm: 'Remove it',
                            cancel: 'Keep it',
                            destructive: true,
                            send: (_, on) => router.delete('/settings/calendar/own', { preserveScroll: true, ...on }),
                        })
                    }
                >
                    Remove the Expend calendar from Google
                </Button>
            )}
        </div>
    );
}

/** The secret address: kept as the fallback for when Expend can't read your calendar from Google. */
function SecretAddress({ saved }: { saved: boolean }) {
    const form = useForm({ calendar_ics_url: '', clear_calendar: false as boolean });

    return (
        <form
            className="space-y-2 text-sm"
            onSubmit={(e) => {
                e.preventDefault();
                form.put('/settings/integrations/calendar', { preserveScroll: true, onSuccess: () => form.reset() });
            }}
        >
            <h4 className="font-medium">Secret address (fallback)</h4>
            <p className="text-muted-foreground">
                Paste your Google Calendar’s “Secret address in iCal format” (Settings › your calendar › Integrate calendar). It’s stored encrypted
                and only read. Used only when Expend can’t read your calendar from Google.
            </p>
            <Input
                type="url"
                aria-label="Secret address"
                placeholder={saved ? 'An address is saved. Paste a new one to replace it.' : 'https://calendar.google.com/calendar/ical/…/basic.ics'}
                value={form.data.calendar_ics_url}
                onChange={(e) => form.setData('calendar_ics_url', e.target.value)}
            />
            {Object.values(form.errors).map((e) => (
                <p key={e} className={red}>
                    {e}
                </p>
            ))}
            <div className="flex flex-wrap items-center gap-3">
                <Button className="h-10" disabled={form.processing || (!form.data.calendar_ics_url && !form.data.clear_calendar)}>
                    Save
                </Button>
                {saved && (
                    <label className="flex min-h-10 items-center gap-2">
                        <Checkbox checked={form.data.clear_calendar} onCheckedChange={(v) => form.setData('clear_calendar', !!v)} />
                        Remove the saved address
                    </label>
                )}
            </div>
        </form>
    );
}
