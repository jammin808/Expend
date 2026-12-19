import HeadingSmall from '@/components/heading-small';
import { Button } from '@/components/ui/button';
import { type GoogleAccess } from '@/types/calendar';
import { router } from '@inertiajs/react';
import { Check, Minus } from 'lucide-react';

const connect = () => router.post('/settings/gmail/connect');

/**
 * At the top of Settings › Integrations while a calendar permission is missing from a sign-in made before Expend asked
 * for them: one press of Reconnect Google lets the calendar, call sheets and Expend's own calendar in.
 */
export function GoogleBanner({ google, configured }: { google: GoogleAccess; configured: boolean }) {
    if (!google.banner) return null;
    return (
        <div className="flex flex-wrap items-center gap-3 rounded-lg border border-sky-300 bg-sky-50 p-3 text-sm dark:border-sky-800 dark:bg-sky-950">
            <p className="min-w-0 flex-1">
                New: Expend can read your Google calendars directly, fetch call sheets and keep its own calendar. Reconnect Google once to allow it.
            </p>
            {configured && (
                <Button className="h-10" onClick={connect}>
                    {google.button}
                </Button>
            )}
        </div>
    );
}

/**
 * Settings › Integrations › Google (#google, above Gmail): what the one Google sign-in lets Expend do, a row each,
 * what's missing, and Reconnect Google.
 */
export default function GoogleAccessBlock({ google, configured }: { google: GoogleAccess; configured: boolean }) {
    const missing = google.scopes.some((s) => !s.allowed);

    return (
        <section id="google" className="scroll-mt-20 space-y-4">
            <HeadingSmall
                title="What Google lets Expend do"
                description="One Google sign-in for your email, your calendars and files on calendar entries. Expend never sends anything, changes your own calendar entries or moves money without your press."
            />
            <ul className="divide-y rounded-lg border text-sm">
                {google.scopes.map((s) => (
                    <li key={s.key} className="flex min-h-10 items-center gap-3 px-3 py-2">
                        {s.allowed ? (
                            <Check className="size-4 shrink-0 text-emerald-700 dark:text-emerald-400" aria-hidden="true" />
                        ) : (
                            <Minus className="text-muted-foreground size-4 shrink-0" aria-hidden="true" />
                        )}
                        <span className="min-w-0 flex-1">{s.words}</span>
                        <span className={s.allowed ? 'shrink-0 text-emerald-700 dark:text-emerald-400' : 'text-muted-foreground shrink-0'}>
                            {s.allowed ? 'Allowed' : 'Not allowed yet'}
                        </span>
                    </li>
                ))}
            </ul>
            {missing && google.connected && (
                <p className="text-sm">
                    Expend works with what you allowed. To allow the rest, press Reconnect Google and tick every box on Google’s screen.
                </p>
            )}
            {!google.connected && (
                <p className="text-muted-foreground text-sm">
                    {configured
                        ? `Not connected yet. Press ${google.button} and tick every box on Google’s screen.`
                        : 'Not connected yet. Set up the Google sign-in under Gmail below first.'}
                </p>
            )}
            {configured && (missing || !google.connected) && (
                <Button variant="outline" className="h-10" onClick={connect}>
                    {google.button}
                </Button>
            )}
            {/* Before the sign-in is set up, the Gmail steps below name the three APIs to switch on. */}
            {google.switches && configured && (
                <p className="text-muted-foreground text-xs">
                    For the calendar and call sheets, Google also needs two switches in your Google Cloud project (the one Expend’s sign-in belongs
                    to): under APIs & Services › Library, switch on “Google Calendar API” and “Google Drive API”, then press{' '}
                    {missing || !google.connected ? google.button : 'Sync now under Calendar'}. Until then, Expend reads your calendar’s secret
                    address every hour, as before.
                </p>
            )}
        </section>
    );
}
