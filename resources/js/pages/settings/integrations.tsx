import { askFirst } from '@/components/confirm-sheet';
import HeadingSmall from '@/components/heading-small';
import { NativeSelect } from '@/components/native-select';
import CalendarSettings from '@/components/settings/calendar-settings';
import GoogleAccessBlock, { GoogleBanner } from '@/components/settings/google-access';
import { toast } from '@/components/toaster';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import AppLayout from '@/layouts/app-layout';
import SettingsLayout from '@/layouts/settings/layout';
import { londonToday } from '@/lib/format';
import { type CalendarSettings as CalendarProps, type GoogleAccess } from '@/types/calendar';
import { Head, Link, router, useForm } from '@inertiajs/react';
import { useEffect, useState } from 'react';

interface Props {
    /** Stage C: what Google lets Expend do (the block above Gmail), and the Calendar block. */
    google: GoogleAccess;
    calendar: CalendarProps;
    ai: {
        key_set: boolean;
        key_from_env: boolean;
        model: string;
        models: Record<string, string>;
        effort: string;
        cap_usd: number;
        usage: { usd: number; calls: number; web_searches?: number };
        suggestions: boolean;
        extraction: string;
        web_research: boolean;
    };
    business: { name: string | null; address: string | null; email: string | null; bank: string | null; prefix: string; terms: number };
    email: { host: string | null; port: number; username: string | null; password_set: boolean; allowed: string };
    telegram: { token_set: boolean; paired: boolean; pairing_code: string | null; webhook: string };
    starling: {
        connected: boolean;
        accounts: { uid: string; name: string; account_id: number; synced_to: string | null }[];
        last: { at: string; results: { account: string; result: string; ok: boolean }[] } | null;
        app_accounts: { id: number; name: string }[];
        /** Older servers don't send it. */
        tax_pot?: TaxPotSettings;
    };
    mail: {
        method: string;
        chosen: string | null;
        smtp_host: string;
        smtp_port: number;
        smtp_username: string | null;
        smtp_password_set: boolean;
        from_address: string | null;
        default_from: string;
        to: string;
    };
    gmail: {
        configured: boolean;
        connected: boolean;
        account: string | null;
        client_id: string | null;
        redirect_uri: string;
        /** The connect button's words: "Connect Google" before the first connection, "Reconnect Google" after it. */
        button: string;
        last_result: { ok: boolean; message: string; at: string } | null;
        searches: { key: string; label: string; query: string; default: string }[];
        /** Connected for the calendar only (Gmail's box left unticked): Google didn't allow Expend to read Gmail at all. */
        can_read: boolean;
        can_label: boolean;
        label: string;
        label_on: boolean;
        label_status: { at: string; labelled_jobs: number; missing: string[] } | null;
        labelled: number;
        /** Expend's own "Expend/Needs you" label: your switch, how many emails carry it, and how the last change went. */
        needs_you: {
            label: string;
            on: boolean;
            colour: string;
            count: number;
            status: { at: string; ok: boolean; message: string | null; deleted_by_you: boolean } | null;
        };
        /** "Expend can't see your Gmail" while connected (M7): since when and why; pressing Reconnect Google lets it in. */
        blind: { since: string | null; why: string } | null;
        /** Read only, with an invoice waiting in drafts it can't check: reading works, so this isn't "can't see Gmail". */
        drafts_unchecked: boolean;
        /** The hourly check (Stage M). */
        check: GmailCheckState;
        /** What Expend read: the newest emails it kept from Gmail and the forwarding mailbox, and why. */
        reads: GmailRead[];
        /** Forwarded emails it couldn't read and marked as read in the mailbox. */
        mailbox_given_up: { subject: string; at: string }[];
    };
}

interface GmailRead {
    id: number;
    document_id: number;
    at: string | null;
    route: 'gmail' | 'forwarded';
    sender_name: string | null;
    subject: string | null;
    reason_words: string | null;
}

interface GmailCheckState {
    running: boolean;
    last: { at: string; status: string; mode: string | null; seen: number; kept: number; skipped: number; error: string | null } | null;
    /** Kept emails waiting to be fetched. */
    waiting: number;
    can_check: boolean;
    /** Kept emails waiting for the hourly reading allowance. */
    reading: number;
    per_hour: number;
    /** When Gmail was connected again after the last check ended (that check's failure is from before). */
    reconnected_at: string | null;
}

/**
 * "Expend/Needs you": its chip, what it's for, and your switch. The switch saves at once, with the Gmail settings as
 * they are saved (never what's typed and not saved yet below), so turning it on or off never changes anything else.
 */
function NeedsYouRow({ gmail }: { gmail: Props['gmail'] }) {
    const n = gmail.needs_you;
    const [busy, setBusy] = useState(false);
    const toggle = (on: boolean) => {
        setBusy(true);
        router.put(
            '/settings/integrations/gmail',
            {
                client_id: gmail.client_id ?? '',
                queries: Object.fromEntries(gmail.searches.map((q) => [q.key, q.query])),
                label_invoiced: gmail.label_on,
                label_needs_you: on,
            },
            { preserveScroll: true, onFinish: () => setBusy(false) },
        );
    };

    return (
        <div className="space-y-1">
            <div className="flex flex-wrap items-center gap-3">
                {/* Gmail's own orange; dark words on it, as white ones would be hard to read. */}
                <span
                    className="inline-flex items-center rounded px-1.5 py-0.5 text-xs font-medium text-neutral-900"
                    style={{ backgroundColor: n.colour }}
                >
                    {n.label}
                </span>
                {n.on && (
                    <span className="text-muted-foreground">
                        On {n.count} email{n.count === 1 ? '' : 's'} now
                    </span>
                )}
            </div>
            <p className="text-muted-foreground text-xs">
                On emails that need you: a reply about an unpaid invoice, a remittance, a possible PO. It comes off when you deal with the to-do item.
            </p>
            {!n.on && n.status?.deleted_by_you && (
                <p className="text-xs text-amber-700 dark:text-amber-400">You deleted the {n.label} label in Gmail, so Expend stopped adding it.</p>
            )}
            <label className="flex min-h-10 items-center gap-2 text-sm">
                <Checkbox checked={n.on} disabled={busy} onCheckedChange={(v) => toggle(!!v)} />
                Use this label
            </label>
        </div>
    );
}

/** "14:11", in UK time. */
const clock = (iso: string) => new Date(iso).toLocaleTimeString('en-GB', { hour: '2-digit', minute: '2-digit', timeZone: 'Europe/London' });

/** "12 Dec 14:03", in UK time. */
const dayClock = (iso: string) =>
    new Date(iso)
        .toLocaleString('en-GB', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit', timeZone: 'Europe/London' })
        .replace(',', '');

/** "12 Dec", in UK time. */
const day = (iso: string) => new Date(iso).toLocaleDateString('en-GB', { day: 'numeric', month: 'short', timeZone: 'Europe/London' });

/** The UK day of a time, to tell whether it was today. */
const ukDay = (at: Date) => at.toLocaleDateString('en-GB', { timeZone: 'Europe/London' });

/** "14:11" today, else "12 Dec 14:03": a check from another day says which. */
const when = (iso: string) => (ukDay(new Date(iso)) === ukDay(new Date()) ? clock(iso) : dayClock(iso));

/** Why a check stopped, worded to follow a colon (InvoiceEmails::reason): "Gmail …" stays, anything else starts small. */
const why = (error: string | null) => {
    const text = (error ?? 'Gmail didn’t answer').trim().replace(/\.$/, '');
    return /^(Gmail|Google|Expend|[A-Z]{2,}|[A-Z]+-\d)/.test(text) ? text : text.charAt(0).toLowerCase() + text.slice(1);
};

/** What the last check found, or why it didn't finish (with its day when it wasn't today); whether that's a problem. */
function gmailCheckWords(last: GmailCheckState['last'], checking: boolean, reconnectedAt: string | null = null): { words: string; bad: boolean } {
    if (checking) return { words: 'Checking now…', bad: false };
    if (!last) return { words: 'Not checked yet: the first check looks back 14 days.', bad: false };
    // A check that failed before Gmail was connected again isn't today's news: the next one shows here.
    if (reconnectedAt && (last.status === 'failed' || last.status === 'blind'))
        return { words: `Connected again ${when(reconnectedAt)}: the next check shows here in a minute or two.`, bad: false };
    if (last.status === 'blind') return { words: `Last check ${when(last.at)} couldn’t read Gmail: ${why(last.error)}.`, bad: true };
    if (last.status === 'failed') {
        const stopped = !last.error || /^Stopped before it finished/i.test(last.error);
        return { words: `Last check ${when(last.at)} didn’t finish${stopped ? '' : `: ${why(last.error)}`}. It tries again next hour.`, bad: true };
    }
    const counts = `Last check ${when(last.at)}: ${last.seen} new, ${last.kept} kept, ${last.skipped} skipped.`;
    if (last.status !== 'partial') return { words: counts, bad: false };

    return last.error
        ? { words: `${counts} ${why(last.error).replace(/^./, (c) => c.toUpperCase())}: some emails wait for the next check.`, bad: true }
        : { words: `${counts} Some emails wait for the next check.`, bad: false };
}

/**
 * The hourly Gmail check: what the last one found, and Check now. From the press until the check has finished it says
 * "Checking now…", and the Gmail part of the page is asked for again every 10 seconds, for 3 minutes at most.
 */
function GmailCheckRow({ check }: { check: GmailCheckState }) {
    const [busy, setBusy] = useState(false);
    const [pressed, setPressed] = useState<{ last: string | null } | null>(null);
    const finished = pressed !== null && !check.running && (check.last?.at ?? null) !== pressed.last;
    const polling = check.running || (pressed !== null && !finished);

    useEffect(() => {
        if (!polling) return;
        const started = Date.now();
        const timer = window.setInterval(() => {
            if (Date.now() - started > 180_000) {
                window.clearInterval(timer);
                setPressed(null);
                return;
            }
            router.reload({ only: ['gmail'] });
        }, 10_000);
        return () => window.clearInterval(timer);
    }, [polling]);

    // Queued but not started yet counts as checking: the press is answered at once.
    const { words, bad } = gmailCheckWords(check.last, polling, check.reconnected_at);

    return (
        <div className="flex flex-wrap items-center gap-3">
            <p className={bad ? 'text-rose-700 dark:text-rose-400' : 'text-muted-foreground'} aria-live="polite">
                {words}
                {check.reading > 0 &&
                    ` ${check.reading} kept email${check.reading === 1 ? '' : 's'} wait${check.reading === 1 ? 's' : ''} to be read: Expend reads up to ${check.per_hour} an hour.`}
            </p>
            <Button
                variant="outline"
                className="h-10"
                disabled={!check.can_check || check.running || busy || polling}
                onClick={() =>
                    router.post(
                        '/settings/gmail/check',
                        {},
                        {
                            preserveScroll: true,
                            onStart: () => setBusy(true),
                            onFinish: () => setBusy(false),
                            onSuccess: () => setPressed({ last: check.last?.at ?? null }),
                        },
                    )
                }
            >
                Check now
            </Button>
        </div>
    );
}

/** What Expend read: each kept email with why, a tap opens it. Skipped mail is only counted, never listed. */
function GmailReadLog({ reads, givenUp }: { reads: GmailRead[]; givenUp: { subject: string; at: string }[] }) {
    return (
        <details className="rounded-lg border text-sm">
            <summary className="flex min-h-10 cursor-pointer items-center px-3 font-medium">What Expend read ({reads.length})</summary>
            <div className="space-y-2 px-3 pb-3">
                {reads.length === 0 ? (
                    <p className="text-muted-foreground">Nothing yet.</p>
                ) : (
                    <ul className="divide-y">
                        {reads.map((r) => (
                            <li key={r.id}>
                                <Link href={`/documents/${r.document_id}`} className="block min-h-10 py-2 hover:underline">
                                    {[
                                        r.at ? dayClock(r.at) : null,
                                        r.route === 'gmail' ? 'Gmail' : 'Forwarded',
                                        r.sender_name,
                                        r.subject ? `“${r.subject}”` : null,
                                        r.reason_words,
                                    ]
                                        .filter(Boolean)
                                        .join(' · ')}
                                </Link>
                            </li>
                        ))}
                    </ul>
                )}
                <p className="text-muted-foreground">Mail that doesn’t look like work is skipped: Expend notes only how many, never what it was.</p>
                {givenUp.length > 0 && (
                    <p className="text-rose-700 dark:text-rose-400">
                        {givenUp.length === 1 ? '1 forwarded email' : `${givenUp.length} forwarded emails`} couldn’t be read and{' '}
                        {givenUp.length === 1 ? 'was' : 'were'} marked as read in the mailbox: {givenUp.map((g) => `“${g.subject}”`).join(', ')}.
                    </p>
                )}
            </div>
        </details>
    );
}

interface TaxPotSettings {
    chosen: { account_uid: string; kind: string; uid: string; name: string } | null;
    last: { ok: boolean; pence?: number; currency?: string; name?: string; at: string; error?: string } | null;
    /** Your Spaces, only when you asked to choose one (?spaces=1). */
    spaces: { key: string; name: string; kind: string; pence: number; currency: string }[] | null;
    error: 'scope' | 'failed' | null;
    scopes: string;
}

const pounds = (pence: number) => '£' + Math.round(pence / 100).toLocaleString('en-GB');

/** Which Starling Space holds money for tax: read only, to show it against what's due by 31 January. */
function TaxPotChooser({ pot }: { pot: TaxPotSettings }) {
    const key = pot.chosen ? `${pot.chosen.account_uid}|${pot.chosen.kind}|${pot.chosen.uid}` : '';
    const scope = pot.error === 'scope' || (pot.last && !pot.last.ok && pot.last.error === 'scope');
    return (
        <div className="space-y-2 rounded-lg border p-3">
            <p className="font-medium">Tax pot</p>
            <p className="text-muted-foreground">
                Choose the Space you keep tax money in, and the dashboard shows it against what’s due by 31 January. Expend only reads its balance: it
                never moves money.
            </p>
            {pot.chosen && (
                <p>
                    Using “{pot.chosen.name}”
                    {pot.last?.ok && pot.last.pence !== undefined
                        ? `: ${pounds(pot.last.pence)}, read ${new Date(pot.last.at).toLocaleString('en-GB', { dateStyle: 'medium', timeStyle: 'short' })}.`
                        : '.'}
                    {pot.last && !pot.last.ok && pot.last.error === 'missing' && ' Starling no longer has that Space: choose another.'}
                </p>
            )}
            {scope && (
                <p className="text-amber-700 dark:text-amber-400">
                    Starling’s token can’t read your Spaces. To show the tax pot, make a new token with {pot.scopes} ticked as well and connect it
                    again. Everything else carries on without it.
                </p>
            )}
            {pot.error === 'failed' && (
                <p className="text-rose-700 dark:text-rose-400">Starling couldn’t list your Spaces just now. Try again later.</p>
            )}
            {pot.spaces ? (
                <NativeSelect
                    className="h-8 w-72"
                    value={key}
                    aria-label="Space used as the tax pot"
                    onChange={(e) => router.put('/settings/starling/tax-pot', { tax_pot: e.target.value }, { preserveScroll: true })}
                >
                    <option value="">No tax pot</option>
                    {pot.spaces.map((sp) => (
                        <option key={sp.key} value={sp.key}>
                            {sp.name} · {pounds(sp.pence)}
                        </option>
                    ))}
                </NativeSelect>
            ) : (
                <Button
                    size="sm"
                    variant="outline"
                    onClick={() =>
                        router.get('/settings/integrations', { spaces: 1 }, { preserveScroll: true, preserveState: true, only: ['starling'] })
                    }
                >
                    {pot.chosen ? 'Choose another Space…' : 'Choose a Space…'}
                </Button>
            )}
        </div>
    );
}

/** What the server refused, under its form: without it a refused save looks as if nothing happened. */
function FormErrors({ errors }: { errors: Record<string, string> }) {
    const messages = [...new Set(Object.values(errors))];
    if (messages.length === 0) return null;
    return (
        <div role="alert" className="space-y-1">
            {messages.map((e) => (
                <p key={e} className="text-sm text-rose-700 dark:text-rose-400">
                    {e}
                </p>
            ))}
        </div>
    );
}

/** For buttons that aren't a form: show the first thing refused as a message. */
const failed = (errors: Record<string, string>) => toast(Object.values(errors)[0] ?? 'That didn’t work. Try again.', 'error');

/** Yesterday in the UK (YYYY-MM-DD): the last day Starling can import, as the server counts it. */
const yesterday = () => {
    const d = new Date(`${londonToday()}T12:00:00Z`);
    d.setUTCDate(d.getUTCDate() - 1);
    return d.toISOString().slice(0, 10);
};

/** The day to import from, as the server takes it: after 1 January 2015 and before today. */
const importFromProblem = (from: string) =>
    from <= '2015-01-01' ? 'Pick a day after 1 January 2015.' : from > yesterday() ? 'Pick a day before today.' : null;

export default function Integrations({ ai, business, email, telegram, gmail, mail: out, starling, google, calendar }: Props) {
    const starlingForm = useForm({ token: '' });
    const aiForm = useForm({
        api_key: '',
        model: ai.model,
        effort: ai.effort,
        cap_usd: String(ai.cap_usd ?? 40),
        suggestions: ai.suggestions,
        extraction: ai.extraction ?? 'on_demand',
        web_research: ai.web_research,
    });
    const biz = useForm({
        name: business.name ?? '',
        address: business.address ?? '',
        email: business.email ?? '',
        bank: business.bank ?? '',
        prefix: business.prefix ?? 'INV-',
        terms: String(business.terms ?? 30),
    });
    const mail = useForm({
        host: email.host ?? '',
        port: String(email.port ?? 993),
        username: email.username ?? '',
        password: '',
        allowed: email.allowed ?? '',
    });
    // Save and Save and check now send the same form, so what's refused shows under it either way.
    const saveMail = (test: boolean) => {
        mail.transform((data) => ({ ...data, test }));
        mail.put('/settings/integrations/email', { preserveScroll: true, onSuccess: () => mail.setData('password', '') });
    };
    const tg = useForm({ token: '' });
    const send = useForm({
        method: out.method === 'log' ? 'server' : out.method,
        smtp_host: out.smtp_host ?? 'smtp.hostinger.com',
        smtp_port: String(out.smtp_port ?? 465),
        smtp_username: out.smtp_username ?? '',
        smtp_password: '',
        from_address: out.from_address ?? '',
    });
    const gm = useForm({
        client_id: gmail.client_id ?? '',
        client_secret: '',
        queries: Object.fromEntries(gmail.searches.map((q) => [q.key, q.query])) as Record<string, string>,
        label_invoiced: gmail.label_on,
    });

    return (
        <AppLayout breadcrumbs={[{ title: 'Settings', href: '/settings/integrations' }]}>
            <Head title="Integrations" />
            <SettingsLayout>
                <div className="space-y-10">
                    <GoogleBanner google={google} configured={gmail.configured} />
                    <GoogleAccessBlock google={google} configured={gmail.configured} />

                    <section id="gmail" className="space-y-4">
                        <HeadingSmall
                            title="Gmail"
                            description="Expend looks at your Gmail every hour for work: POs, replies about invoices, and emails from your clients. It keeps only what looks like work and skips the rest without storing it. It can add and remove its own labels (✓ Invoiced, Expend/Needs you) and write its own drafts for you to send. It never sends, moves or deletes your email; it deletes only its own drafts."
                        />
                        {gmail.last_result && (
                            <p
                                className={
                                    gmail.last_result.ok
                                        ? 'text-sm text-emerald-700 dark:text-emerald-400'
                                        : 'text-sm text-rose-700 dark:text-rose-400'
                                }
                            >
                                {gmail.last_result.message}
                            </p>
                        )}
                        {gmail.connected ? (
                            <div className="space-y-2 text-sm">
                                <div className="flex flex-wrap items-center gap-3">
                                    <p className="font-medium text-emerald-700 dark:text-emerald-400">
                                        Connected as {gmail.account}
                                        {gmail.blind
                                            ? '.'
                                            : !gmail.can_read
                                              ? ' for the calendar only.'
                                              : gmail.can_label
                                                ? ': it can read your email, add its own labels and write its own drafts.'
                                                : ': it can only read.'}
                                    </p>
                                    <Button variant="ghost" onClick={() => router.delete('/settings/gmail', { preserveScroll: true })}>
                                        Disconnect
                                    </Button>
                                </div>
                                {gmail.blind && (
                                    <div className="flex flex-wrap items-center gap-3">
                                        <p className="text-rose-700 dark:text-rose-400">
                                            Expend can’t see your Gmail{gmail.blind.since ? ` since ${day(gmail.blind.since)}` : ''}:{' '}
                                            {gmail.blind.why}. Until it can, it won’t look for POs or say an invoice wasn’t sent.
                                        </p>
                                        <Button variant="outline" className="h-10" onClick={() => router.post('/settings/gmail/connect')}>
                                            {gmail.button}
                                        </Button>
                                    </div>
                                )}
                                {gmail.can_read && <GmailCheckRow check={gmail.check} />}
                                {gmail.can_label ? (
                                    <>
                                        <div className="flex flex-wrap items-center gap-3">
                                            <span className="inline-flex items-center rounded bg-[#16a766] px-1.5 py-0.5 text-xs font-medium text-white">
                                                {gmail.label}
                                            </span>
                                            <span className="text-muted-foreground">
                                                {gmail.labelled} email{gmail.labelled === 1 ? '' : 's'} labelled
                                                {gmail.label_status ? `, last checked ${gmail.label_status.at.slice(0, 16).replace('T', ' ')}` : ''}
                                            </span>
                                            <Button
                                                size="sm"
                                                variant="outline"
                                                onClick={() => router.post('/settings/gmail/labels', {}, { preserveScroll: true })}
                                                disabled={!gmail.label_on}
                                            >
                                                Update labels now
                                            </Button>
                                        </div>
                                        <NeedsYouRow gmail={gmail} />
                                    </>
                                ) : !gmail.can_read ? (
                                    <p className="text-amber-700 dark:text-amber-400">
                                        Google didn’t allow Expend to read your email, so it can’t look for POs, see replies to invoices or put drafts
                                        in Gmail. Press {gmail.button} and tick “Read your email and add its own labels and drafts”.
                                    </p>
                                ) : (
                                    <p className="text-amber-700 dark:text-amber-400">
                                        This connection can only read.{' '}
                                        {gmail.drafts_unchecked && !gmail.blind
                                            ? 'Expend still looks for POs, but it can’t check the invoice waiting in its drafts, so it won’t say that invoice wasn’t sent. '
                                            : ''}
                                        To get Expend’s labels ({gmail.label}, {gmail.needs_you.label}) and PO requests in your drafts
                                        {gmail.drafts_unchecked && !gmail.blind ? ', and to check that invoice' : ''}, press {gmail.button} and allow
                                        Expend to change your email: it only adds or removes its own labels and writes its own drafts.
                                    </p>
                                )}
                                {!!gmail.label_status?.missing.length && (
                                    <p className="text-muted-foreground text-xs">
                                        Invoiced, but the PO email wasn’t found in Gmail: {gmail.label_status.missing.join(', ')}. Link the PO email
                                        to the job under Documents, or add the PO number on the job.
                                    </p>
                                )}
                            </div>
                        ) : (
                            <ol className="text-muted-foreground list-decimal space-y-1.5 pl-5 text-sm">
                                <li>
                                    Go to console.cloud.google.com and create a project (for example "Expense Ledger"). Under APIs & Services ›
                                    Library, enable the <strong>Gmail API</strong>, the <strong>Google Calendar API</strong> and the{' '}
                                    <strong>Google Drive API</strong>.
                                </li>
                                <li>
                                    Under Google Auth Platform, set up the consent screen: External, your own email as the contact, and this privacy
                                    page: <code className="bg-muted rounded px-1 font-mono text-xs break-all">{route('privacy')}</code>. Under{' '}
                                    <strong>Audience</strong>, press <strong>Publish app</strong> so it's <strong>In production</strong>. Left in
                                    Testing, Google ends the access every 7 days (the app tells you on Telegram, and reconnecting is one click here).
                                </li>
                                <li>
                                    Under Clients, create an OAuth client of type <strong>Web application</strong> with this authorised redirect URI:
                                    <code className="bg-muted mt-1 block rounded px-2 py-1 font-mono text-xs break-all">{gmail.redirect_uri}</code>
                                </li>
                                <li>Paste the client ID and secret below, save, then press {gmail.button}.</li>
                                <li>
                                    Sign in with your Gmail address. Google warns that it hasn't verified the app (it's your own private app): choose
                                    Advanced, then the link to go to the app. Allow it to view and change your email: the app uses that only to read,
                                    to add or remove its own labels ({gmail.label}, {gmail.needs_you.label}) and to write its own drafts for you to
                                    send. If the app is still in Testing, “Access blocked” means the address you signed in with isn't on its test-user
                                    list.
                                </li>
                            </ol>
                        )}
                        {(gmail.connected || gmail.reads.length > 0 || gmail.mailbox_given_up.length > 0) && (
                            <GmailReadLog reads={gmail.reads} givenUp={gmail.mailbox_given_up} />
                        )}
                        <form
                            className="space-y-3"
                            onSubmit={(e) => (
                                e.preventDefault(),
                                gm.put('/settings/integrations/gmail', { preserveScroll: true, onSuccess: () => gm.setData('client_secret', '') })
                            )}
                        >
                            <div className="grid gap-3 sm:grid-cols-2">
                                <Input
                                    placeholder="Client ID (…apps.googleusercontent.com)"
                                    value={gm.data.client_id}
                                    onChange={(e) => gm.setData('client_id', e.target.value)}
                                />
                                <Input
                                    type="password"
                                    autoComplete="off"
                                    placeholder={gmail.configured ? 'Client secret saved (encrypted)' : 'Client secret'}
                                    value={gm.data.client_secret}
                                    onChange={(e) => gm.setData('client_secret', e.target.value)}
                                />
                            </div>
                            {Object.values(gm.errors).map((e) => (
                                <p key={e} className="text-sm text-rose-700 dark:text-rose-400">
                                    {e}
                                </p>
                            ))}
                            <label className="flex min-h-10 items-center gap-2 text-sm md:min-h-0">
                                <Checkbox checked={gm.data.label_invoiced} onCheckedChange={(v) => gm.setData('label_invoiced', !!v)} />
                                Put a green {gmail.label} label on the PO email in Gmail once the job is invoiced (taken off if the invoice is voided)
                            </label>
                            <details className="text-sm">
                                <summary className="text-muted-foreground cursor-pointer">Edit the Gmail searches</summary>
                                <div className="mt-2 space-y-2">
                                    {gmail.searches.map((q) => (
                                        <div key={q.key} className="space-y-1">
                                            <Label>{q.label}</Label>
                                            <Textarea
                                                rows={3}
                                                className="font-mono text-xs"
                                                value={gm.data.queries[q.key]}
                                                onChange={(e) => gm.setData('queries', { ...gm.data.queries, [q.key]: e.target.value })}
                                            />
                                        </div>
                                    ))}
                                    <p className="text-muted-foreground text-xs">
                                        Gmail search syntax. The tax year's dates are added automatically. Clear a box to go back to the default.
                                    </p>
                                </div>
                            </details>
                            <div className="flex gap-2">
                                <Button disabled={gm.processing}>Save</Button>
                                {gmail.configured && (!gmail.connected || (!gmail.can_label && !gmail.blind)) && (
                                    <Button type="button" variant="outline" onClick={() => router.post('/settings/gmail/connect')}>
                                        {gmail.button}
                                    </Button>
                                )}
                            </div>
                        </form>
                    </section>

                    <CalendarSettings calendar={calendar} />

                    <form
                        className="space-y-4"
                        onSubmit={(e) => (
                            e.preventDefault(),
                            aiForm.put('/settings/integrations/ai', { preserveScroll: true, onSuccess: () => aiForm.setData('api_key', '') })
                        )}
                    >
                        <HeadingSmall
                            title="AI (Claude)"
                            description="Reads documents, answers questions and suggests decisions. It never confirms anything; every figure is checked against your records."
                        />
                        <div className="space-y-1.5">
                            <Label>Claude API key</Label>
                            <Input
                                type="password"
                                autoComplete="off"
                                placeholder={
                                    ai.key_from_env
                                        ? 'Set on the server (ANTHROPIC_API_KEY)'
                                        : ai.key_set
                                          ? 'Saved (encrypted). Paste a new key to replace it.'
                                          : 'sk-ant-…'
                                }
                                value={aiForm.data.api_key}
                                onChange={(e) => aiForm.setData('api_key', e.target.value)}
                            />
                            <p className="text-muted-foreground text-xs">
                                From console.anthropic.com › API keys. Stored encrypted; never shown again.
                            </p>
                        </div>
                        <div className="grid gap-3 sm:grid-cols-2">
                            <div className="space-y-1.5 sm:col-span-2">
                                <Label>Model</Label>
                                <NativeSelect value={aiForm.data.model} onChange={(e) => aiForm.setData('model', e.target.value)}>
                                    {Object.entries(ai.models).map(([k, v]) => (
                                        <option key={k} value={k}>
                                            {v}
                                        </option>
                                    ))}
                                </NativeSelect>
                            </div>
                            <div className="space-y-1.5">
                                <Label>Effort</Label>
                                <NativeSelect value={aiForm.data.effort} onChange={(e) => aiForm.setData('effort', e.target.value)}>
                                    <option value="low">Low (fastest, cheapest)</option>
                                    <option value="medium">Medium</option>
                                    <option value="high">High (most careful)</option>
                                </NativeSelect>
                            </div>
                            <div className="space-y-1.5">
                                <Label>Monthly spending cap (US$)</Label>
                                <Input inputMode="decimal" value={aiForm.data.cap_usd} onChange={(e) => aiForm.setData('cap_usd', e.target.value)} />
                            </div>
                            <div className="space-y-1.5">
                                <Label>Reading documents</Label>
                                <NativeSelect value={aiForm.data.extraction} onChange={(e) => aiForm.setData('extraction', e.target.value)}>
                                    <option value="off">Off: nothing is read with AI</option>
                                    <option value="on_demand">Work email automatically, the rest when I press “Read with AI”</option>
                                    <option value="on">Everything automatically when it arrives</option>
                                </NativeSelect>
                            </div>
                            <label className="flex min-h-10 items-center gap-2 self-end pb-2 text-sm md:min-h-0">
                                <Checkbox checked={aiForm.data.suggestions} onCheckedChange={(v) => aiForm.setData('suggestions', !!v)} /> Allow AI
                                suggestions for transactions
                            </label>
                            <label className="flex items-start gap-2 text-sm sm:col-span-2">
                                <Checkbox
                                    className="mt-0.5"
                                    checked={aiForm.data.web_research}
                                    onCheckedChange={(v) => aiForm.setData('web_research', !!v)}
                                />
                                <span>
                                    Let the assistant check the law online
                                    <span className="text-muted-foreground block text-xs">
                                        Only legislation.gov.uk, GOV.UK and HMRC manuals, and published court and tribunal judgments. The app tells
                                        the assistant to search only for the law, never your details. About 1¢ per search.
                                    </span>
                                </span>
                            </label>
                        </div>
                        <p className="text-muted-foreground text-xs">
                            This month: {ai.usage.calls} requests{ai.usage.web_searches ? `, ${ai.usage.web_searches} law searches` : ''}, about $
                            {Number(ai.usage.usd).toFixed(2)} (estimate from published prices).
                        </p>
                        <FormErrors errors={aiForm.errors} />
                        <Button disabled={aiForm.processing}>Save AI settings</Button>
                    </form>

                    <form
                        className="space-y-4"
                        onSubmit={(e) => (e.preventDefault(), biz.put('/settings/integrations/business', { preserveScroll: true }))}
                    >
                        <HeadingSmall title="Your business (for invoices)" description="Printed on every invoice." />
                        <div className="grid gap-3 sm:grid-cols-2">
                            <Input
                                placeholder="Business or trading name"
                                value={biz.data.name}
                                onChange={(e) => biz.setData('name', e.target.value)}
                            />
                            <Input placeholder="Email" value={biz.data.email} onChange={(e) => biz.setData('email', e.target.value)} />
                            <Textarea
                                className="sm:col-span-2"
                                placeholder="Address"
                                value={biz.data.address}
                                onChange={(e) => biz.setData('address', e.target.value)}
                            />
                            <Textarea
                                className="sm:col-span-2"
                                placeholder="Payment details (account name, sort code, account number). Stored encrypted."
                                value={biz.data.bank}
                                onChange={(e) => biz.setData('bank', e.target.value)}
                            />
                            <div className="space-y-1.5">
                                <Label>Invoice number prefix</Label>
                                <Input value={biz.data.prefix} onChange={(e) => biz.setData('prefix', e.target.value)} />
                            </div>
                            <div className="space-y-1.5">
                                <Label>Default payment terms (days)</Label>
                                <Input inputMode="numeric" value={biz.data.terms} onChange={(e) => biz.setData('terms', e.target.value)} />
                            </div>
                        </div>
                        <FormErrors errors={biz.errors} />
                        <Button disabled={biz.processing}>Save business details</Button>
                    </form>

                    <form
                        id="sending"
                        className="space-y-4"
                        onSubmit={(e) => (
                            e.preventDefault(),
                            send.put('/settings/integrations/mail', { preserveScroll: true, onSuccess: () => send.setData('smtp_password', '') })
                        )}
                    >
                        <HeadingSmall
                            title="Sending email"
                            description="Used for invoices and reminders you email from Expend, password reset links and test emails."
                        />
                        <div className="space-y-2 text-sm">
                            {[
                                ['server', 'From this web server', 'No setup. Some providers put these in spam.'],
                                ['smtp', 'From your mailbox (recommended)', 'Sent and signed by your email provider, so it arrives reliably.'],
                                ['off', 'Off', 'Nothing is sent: invoices can’t be emailed from here and password reset won’t work.'],
                            ].map(([value, label, hint]) => (
                                <label key={value} className="flex min-h-10 items-start gap-2 md:min-h-0">
                                    <input
                                        type="radio"
                                        name="mail-method"
                                        className="mt-1"
                                        checked={send.data.method === value}
                                        onChange={() => send.setData('method', value)}
                                    />
                                    <span>
                                        {label} <span className="text-muted-foreground">· {hint}</span>
                                    </span>
                                </label>
                            ))}
                        </div>
                        {send.data.method === 'smtp' && (
                            <div className="grid gap-3 sm:grid-cols-2">
                                <Input
                                    placeholder="Server, e.g. smtp.hostinger.com"
                                    value={send.data.smtp_host}
                                    onChange={(e) => send.setData('smtp_host', e.target.value)}
                                />
                                <Input
                                    placeholder="Port"
                                    inputMode="numeric"
                                    value={send.data.smtp_port}
                                    onChange={(e) => send.setData('smtp_port', e.target.value)}
                                />
                                <Input
                                    placeholder="Mailbox address"
                                    autoComplete="off"
                                    value={send.data.smtp_username}
                                    onChange={(e) => send.setData('smtp_username', e.target.value)}
                                />
                                <Input
                                    type="password"
                                    autoComplete="off"
                                    placeholder={out.smtp_password_set ? 'Password saved (encrypted)' : 'Mailbox password'}
                                    value={send.data.smtp_password}
                                    onChange={(e) => send.setData('smtp_password', e.target.value)}
                                />
                            </div>
                        )}
                        <div className="space-y-1.5">
                            <Label>From address</Label>
                            <Input
                                placeholder={out.default_from}
                                value={send.data.from_address}
                                onChange={(e) => send.setData('from_address', e.target.value)}
                            />
                        </div>
                        {Object.values(send.errors).map((e) => (
                            <p key={e} className="text-sm text-rose-700 dark:text-rose-400">
                                {e}
                            </p>
                        ))}
                        <div className="flex flex-wrap gap-2">
                            <Button disabled={send.processing}>Save</Button>
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => router.post('/settings/integrations/mail/test', {}, { preserveScroll: true })}
                            >
                                Send a test email to {out.to}
                            </Button>
                        </div>
                    </form>

                    <section id="starling" className="space-y-4">
                        <HeadingSmall
                            title="Starling: import statements automatically"
                            description="Every morning the app downloads Starling’s statement for the days since the last import and imports it like a file you upload: the running balance is checked (anything that doesn’t add up is held for you) and overlapping days never duplicate. It uses your own read-only token: it can’t move money or change anything."
                        />
                        {starling.connected ? (
                            <div className="space-y-3 text-sm">
                                <ul className="divide-y rounded-lg border">
                                    {starling.accounts.map((a) => (
                                        <li key={a.uid} className="flex flex-wrap items-center justify-between gap-2 p-2">
                                            <span>
                                                Starling “{a.name}”{a.synced_to ? `, imported up to ${a.synced_to}` : ', not imported yet'}
                                            </span>
                                            <NativeSelect
                                                className="h-8 w-56"
                                                value={a.account_id}
                                                aria-label={`Account for Starling ${a.name}`}
                                                onChange={(e) =>
                                                    router.patch(
                                                        '/settings/starling',
                                                        { uid: a.uid, account_id: Number(e.target.value) },
                                                        { preserveScroll: true, onError: failed },
                                                    )
                                                }
                                            >
                                                {starling.app_accounts.map((acc) => (
                                                    <option key={acc.id} value={acc.id}>
                                                        into {acc.name}
                                                    </option>
                                                ))}
                                            </NativeSelect>
                                        </li>
                                    ))}
                                </ul>
                                {starling.tax_pot && <TaxPotChooser pot={starling.tax_pot} />}
                                {starling.last && (
                                    <div className="text-muted-foreground text-xs">
                                        Last import {new Date(starling.last.at).toLocaleString('en-GB', { dateStyle: 'medium', timeStyle: 'short' })}:
                                        {starling.last.results.map((r) => (
                                            <p key={r.account} className={r.ok ? '' : 'text-rose-700 dark:text-rose-400'}>
                                                {r.account}: {r.result}
                                            </p>
                                        ))}
                                    </div>
                                )}
                                <div className="flex flex-wrap gap-2">
                                    <Button onClick={() => router.post('/settings/starling/sync', {}, { preserveScroll: true, onError: failed })}>
                                        Import now
                                    </Button>
                                    <Button
                                        variant="outline"
                                        onClick={() =>
                                            askFirst({
                                                title: 'Import from a date',
                                                description:
                                                    'For catching up on earlier months: each linked account imports from that day to yesterday.',
                                                field: {
                                                    kind: 'date',
                                                    label: 'Import from',
                                                    required: true,
                                                    min: '2015-01-02',
                                                    max: yesterday(),
                                                    check: importFromProblem,
                                                },
                                                confirm: 'Import',
                                                send: (from, on) => router.post('/settings/starling/sync', { from }, { preserveScroll: true, ...on }),
                                            })
                                        }
                                    >
                                        Import from a date…
                                    </Button>
                                    <Button variant="ghost" onClick={() => router.delete('/settings/starling', { preserveScroll: true })}>
                                        Disconnect
                                    </Button>
                                </div>
                            </div>
                        ) : (
                            <form
                                className="space-y-2 text-sm"
                                onSubmit={(e) => {
                                    e.preventDefault();
                                    starlingForm.post('/settings/starling', { preserveScroll: true, onSuccess: () => starlingForm.reset() });
                                }}
                            >
                                <ol className="text-muted-foreground list-decimal space-y-1 pl-5">
                                    <li>
                                        Sign in at developer.starlingbank.com with your Starling details, open <strong>Personal Access</strong> and
                                        create a token for your business account.
                                    </li>
                                    <li>
                                        Tick only the read permissions for accounts, account lists and CSV statements (nothing that pays or changes).
                                        For the tax pot on the dashboard, tick space:read and balance:read too.
                                    </li>
                                    <li>Paste the token here. It’s stored encrypted.</li>
                                </ol>
                                <div className="flex gap-2">
                                    <Input
                                        type="password"
                                        autoComplete="off"
                                        value={starlingForm.data.token}
                                        onChange={(e) => starlingForm.setData('token', e.target.value)}
                                        placeholder="Starling personal access token"
                                        aria-label="Starling personal access token"
                                    />
                                    <Button disabled={starlingForm.processing || starlingForm.data.token.length < 20}>Connect</Button>
                                </div>
                                <FormErrors errors={starlingForm.errors} />
                            </form>
                        )}
                    </section>

                    <form className="space-y-4" onSubmit={(e) => (e.preventDefault(), saveMail(false))}>
                        <HeadingSmall
                            title="Forward by email"
                            description="Use a mailbox just for this, not your everyday one: every new message in it is read and filed. Forward POs, invites, production packs and bookings to it. A Gmail filter can forward them automatically (Gmail first emails a confirmation code to the mailbox; open its webmail to see it). Everything it reads is listed under Gmail › What Expend read."
                        />
                        <div className="grid gap-3 sm:grid-cols-2">
                            <Input
                                placeholder="IMAP server, e.g. imap.hostinger.com"
                                value={mail.data.host}
                                onChange={(e) => mail.setData('host', e.target.value)}
                            />
                            <Input placeholder="Port" value={mail.data.port} onChange={(e) => mail.setData('port', e.target.value)} />
                            <Input
                                placeholder="Mailbox address"
                                value={mail.data.username}
                                onChange={(e) => mail.setData('username', e.target.value)}
                            />
                            <Input
                                type="password"
                                autoComplete="off"
                                placeholder={email.password_set ? 'Password saved (encrypted)' : 'Mailbox password'}
                                value={mail.data.password}
                                onChange={(e) => mail.setData('password', e.target.value)}
                            />
                            <div className="space-y-1.5 sm:col-span-2">
                                <Label>Your sending addresses (comma separated)</Label>
                                <Input
                                    placeholder="you@gmail.com, you@your-domain"
                                    value={mail.data.allowed}
                                    onChange={(e) => mail.setData('allowed', e.target.value)}
                                />
                                <p className="text-muted-foreground text-xs">
                                    Mail you forward from these, including Gmail’s automatic forwarding, is taken in. Anything else, or anything that
                                    fails the sender checks, waits for your approval in Documents.
                                </p>
                            </div>
                        </div>
                        <FormErrors errors={mail.errors} />
                        <div className="flex gap-2">
                            <Button disabled={mail.processing}>Save</Button>
                            <Button type="button" variant="outline" disabled={mail.processing} onClick={() => saveMail(true)}>
                                Save and check now
                            </Button>
                        </div>
                        <details className="rounded-lg border p-3 text-sm">
                            <summary className="cursor-pointer font-medium">Forward from Gmail automatically (no weekly reconnecting)</summary>
                            <div className="text-muted-foreground mt-2 space-y-2">
                                <p>
                                    Google ends the app’s Gmail connection every 7 days while your Google app is in Testing. Gmail filters that
                                    forward job paperwork to this mailbox keep things flowing without that: set them up once.
                                </p>
                                <ol className="list-decimal space-y-1 pl-5">
                                    <li>Save the mailbox above first, so the app is reading it.</li>
                                    <li>
                                        In Gmail on a computer: Settings (cog) › See all settings › <strong>Forwarding and POP/IMAP</strong> › Add a
                                        forwarding address › enter this mailbox’s address.
                                    </li>
                                    <li>
                                        Gmail emails a confirmation code to the mailbox. It arrives in <strong>Documents</strong>, held for approval
                                        (it’s from Google, not you): open it to see the code, enter the code in Gmail, then delete it. Don’t turn on
                                        forwarding of all mail.
                                    </li>
                                    <li>
                                        Settings › <strong>Filters and Blocked Addresses</strong> › Create a new filter. Paste one of the searches
                                        below into “Has the words”, press Create filter, tick “Forward it to” this mailbox, and Create filter. Repeat
                                        for each.
                                    </li>
                                </ol>
                                {gmail.searches.map((s) => (
                                    <div key={s.key} className="space-y-1">
                                        <p className="text-foreground font-medium">{s.label}</p>
                                        <div className="flex items-start gap-2">
                                            <code className="bg-muted block max-h-24 flex-1 overflow-auto rounded p-2 text-xs break-all">
                                                {s.query}
                                            </code>
                                            <Button type="button" size="sm" variant="outline" onClick={() => navigator.clipboard?.writeText(s.query)}>
                                                Copy
                                            </Button>
                                        </div>
                                    </div>
                                ))}
                                <p>
                                    Add your Gmail address to “Your sending addresses” above, so forwarded mail is taken in straight away. Forwarding
                                    only applies to new mail; for older mail, use the Gmail searches in Stays & travel.
                                </p>
                            </div>
                        </details>
                    </form>

                    <div className="space-y-4">
                        <HeadingSmall title="Telegram" description="Send files and photos to your own bot, or ask it questions on the go." />
                        {telegram.token_set ? (
                            <div className="space-y-3 text-sm">
                                {telegram.paired ? (
                                    <p className="font-medium text-emerald-700 dark:text-emerald-400">
                                        Connected and paired with your Telegram account.
                                    </p>
                                ) : (
                                    <p>
                                        Bot connected. In Telegram, open your bot and send:{' '}
                                        <span className="bg-muted rounded px-2 py-1 font-mono">/start {telegram.pairing_code}</span>
                                    </p>
                                )}
                                <Button variant="ghost" onClick={() => router.delete('/settings/integrations/telegram', { preserveScroll: true })}>
                                    Disconnect
                                </Button>
                            </div>
                        ) : (
                            <form
                                className="space-y-3"
                                onSubmit={(e) => (
                                    e.preventDefault(),
                                    tg.post('/settings/integrations/telegram', { preserveScroll: true, onSuccess: () => tg.reset() })
                                )}
                            >
                                <ol className="text-muted-foreground list-decimal space-y-1 pl-5 text-sm">
                                    <li>In Telegram, message @BotFather, send /newbot and follow the steps.</li>
                                    <li>Paste the token it gives you here. The site must be live on HTTPS.</li>
                                    <li>Send your bot the pairing code shown next. Only that chat will be accepted.</li>
                                </ol>
                                <Input
                                    type="password"
                                    autoComplete="off"
                                    placeholder="Bot token, e.g. 123456:ABC…"
                                    value={tg.data.token}
                                    onChange={(e) => tg.setData('token', e.target.value)}
                                />
                                <FormErrors errors={tg.errors} />
                                <Button disabled={tg.processing || !tg.data.token}>Connect bot</Button>
                            </form>
                        )}
                    </div>
                </div>
            </SettingsLayout>
        </AppLayout>
    );
}
