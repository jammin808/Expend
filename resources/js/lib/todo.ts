import { type FollowUp, type FollowUpButton, type FollowUpLink } from '@/types';
import { router } from '@inertiajs/react';

/**
 * To-do buttons on the web: where they post, what the server's words look like here, and a post that always ends in
 * words (the server's when it answered; otherwise why it didn't), never a blank screen or a silent nothing.
 */

/** A follow-up that only opens a page ("Check the invoice", "Add days"). */
export function isLink(f: FollowUp): f is FollowUpLink {
    return 'href' in f && typeof f.href === 'string';
}

/** A follow-up that does something when pressed (Undo, or a choice such as Cancelled's "No"). */
export function isButton(f: FollowUp): f is FollowUpButton {
    return 'code' in f && typeof f.code === 'string';
}

/** Where a to-do button posts (its id may hold colons: CostRef's "tx:381:j45"). */
export function todoUrl(b: { code: string; id: string }): string {
    return `/todo/${b.code}/${encodeURIComponent(b.id)}`;
}

/** An address the server wrote in full (https://…/invoices/9#sent) as a path in this app, or null for another site. */
export function localPath(href: string): string | null {
    try {
        const u = new URL(href, window.location.origin);
        return u.origin === window.location.origin ? u.pathname + u.search + u.hash : null;
    } catch {
        return null;
    }
}

/** Whether a link only leads back to this page, as it is (a link with #part still does something: opens a sheet). */
export function isHere(href: string): boolean {
    const path = localPath(href);
    return path !== null && !path.includes('#') && path === window.location.pathname + window.location.search;
}

/** Open a link: a page of this app as an Inertia visit, anything else as a plain one. */
export function openLink(href: string) {
    const path = localPath(href);
    if (path !== null) router.visit(path);
    else window.location.assign(href);
}

/** An address: up to a space, a closing bracket, an angle bracket, a quote or a backslash (as the server reads one). */
const ADDRESS = String.raw`https?:\/\/[^\s)\]>"'<\\“”‘’«»]+`;

/** A link with what goes before it (": " or a space) and a bracket, quote or bold mark round it. */
const LINK = new RegExp(String.raw`(:\s*|\s+)?(\*\*|[*(\["'“‘<«])?(` + ADDRESS + ')', 'gu');

/** What closes each bracket, quote or mark that can go round a link. */
const CLOSE: Record<string, string> = { '(': ')', '[': ']', '"': '"', "'": "'", '“': '”', '‘': '’', '<': '>', '«': '»', '**': '**', '*': '*' };

/**
 * A message as the web shows it. The server's messages carry their addresses written out ("…give it on the job’s
 * page: https://…/jobs/5#cancel"); here each becomes a button, as in Telegram (App\Domain\Telegram\Links::split, which
 * reads a message the same way: Tests\Feature\Telegram\LinksTest runs both), so the words come back without them, and
 * the addresses in the order they came. A ": " or space before a link goes with it, and so does a bracket, quote or
 * bold mark round it; a full stop, comma, ! or ? after it stays; a comma or "and" that brought it in goes when the
 * sentence ends with it, and "…is https://…." reads "…is below."; links listed with commas or "and" go with what's
 * between them; and "…open it here" reads "…open it below".
 */
export function withoutLinks(text: string): { text: string; hrefs: string[] } {
    const hrefs: string[] = [];
    let out = '';
    let pos = 0;
    let listAt: number | null = null;
    for (const m of text.matchAll(LINK)) {
        const at = m.index ?? 0;
        if (at < pos) continue;
        const [all, lead = '', open = '', raw] = m;
        const href = raw.replace(/[.,;:!?*…]+$/u, '');
        let trail = raw.slice(href.length);
        let end = at + all.length;
        let paired = open === '';
        if (!paired) {
            const close = CLOSE[open];
            if (trail.startsWith(close)) {
                trail = trail.slice(close.length);
                paired = true;
            } else if (text.startsWith(close, end)) {
                end += close.length;
                paired = true;
            }
        }
        let between = text.slice(pos, at);
        pos = end;
        if (listAt !== null && /^[ \t]*(?:(?:and|or|&)[ \t]*)?$/iu.test(between)) {
            out = out.slice(0, listAt);
            between = '';
        }
        out += between;
        listAt = null;
        hrefs.push(href);
        if (!paired) {
            // A bracket or quote that nothing closes stays, with the words after it.
            out += lead + open + trail;
            while (text[pos] === ' ' || text[pos] === '\t') pos++;
            continue;
        }
        const endsLine = /^[ \t]*(?:\n|$)/.test(text.slice(pos));
        const tail = trail.replace(/\*/g, '');
        out = out.replace(/(\s)here$/u, '$1below');
        if (tail !== '' ? /^[.!?…]/u.test(tail) : endsLine || /^[.!?…]/u.test(text.slice(pos))) {
            out = out.replace(/(?:[ \t]*[,;:]|[ \t]+(?:and|or|&))[ \t]*$/iu, '').replace(/(\s)(is|are)$/u, '$1$2 below');
        }
        out += tail;
        listAt = tail === '' || tail === ',' || tail === ';' ? out.length - tail.length : null;
    }
    const words = (out + text.slice(pos)).replace(/\s{2,}/g, ' ').trim();
    return { text: words === '' || /[.!?…)]$/.test(words) ? words : `${words}.`, hrefs };
}

/**
 * Where a link goes, in a few words, by its path here (with its ?query and #part): the first that matches. Telegram
 * words its buttons from the same list, in the same order (App\Domain\Telegram\Links::WORDS; a test checks they agree).
 */
const OPEN_WORDS: [RegExp, string][] = [
    [/^\/invoices\/\d+#payments/, 'Link a payment'],
    [/^\/invoices\/\d+/, 'Open the invoice'],
    [/^\/invoices/, 'Open Invoices'],
    [/^\/jobs\/finder/, 'Open Possible jobs'],
    [/^\/jobs\/calendar/, 'Open the calendar'],
    [/^\/jobs\/\d+#cancel/, 'Give the fee'],
    [/^\/jobs\/\d+#days/, 'Add days'],
    [/^\/jobs\/\d+/, 'Open the job'],
    [/^\/opportunities\/\d+/, 'Open the enquiry or offer'],
    [/^\/opportunities/, 'Open Enquiries & offers'],
    [/^\/documents\/\d+/, 'Open the document'],
    [/^\/documents/, 'Open Documents'],
    [/^\/clients\/\d+/, 'Open the client'],
    [/^\/(?:go\?to=\/)?quick\/entries\/\d+/, 'Open the expense'],
    [/^\/inbox/, 'Open the Inbox'],
    [/^\/transactions/, 'Open Transactions'],
    [/^\/mileage/, 'Open Mileage'],
    [/^\/travel/, 'Open Stays & travel'],
    [/^\/todo\/history/, 'Open the findings history'],
    [/^\/todo/, 'Open the to-do list'],
    [/^\/intel\/runs/, 'Open the run log'],
    [/^\/intel/, 'Open the overnight report'],
    [/^\/years\//, 'Open the tax year'],
    [/^\/accounts/, 'Open Accounts'],
    [/^\/imports\/statements\/\d+/, 'Open the statement'],
    [/^\/imports/, 'Open Import'],
    [/^\/connections/, 'Open Connections'],
    [/^\/assistant/, 'Open the Assistant'],
    [/^\/settings\/integrations#gmail/, 'Open Gmail settings'],
    [/^\/settings\/integrations#sending/, 'Open email settings'],
    [/^\/settings\/integrations/, 'Open Integrations'],
    [/^\/settings\/rules/, 'Open Rules'],
    [/^\/settings\/ledger/, 'Open Ledger settings'],
];

/** What a button for an address in a message says: where it goes, in a few words. */
export function openWords(href: string): string {
    if (href.startsWith('https://mail.google.com/')) return 'Open in Gmail';
    const path = localPath(href) ?? '';
    return OPEN_WORDS.find(([re]) => re.test(path))?.[1] ?? 'Open it';
}

/** Why a press got no answer the page could use, in words: never a blank error. */
export function noAnswerWords(status: number): string {
    if (status === 419 || status === 401) return 'You’ve been signed out, or the page is too old. Reload the page and try again.';
    if (status === 429) return 'That’s a lot of tries in a minute. Wait a moment, then try again.';
    if (status >= 500) return 'Something went wrong on Expend’s side. Reload the page to see whether it was done.';
    if (status >= 400) return 'That wasn’t accepted. Reload the page and try again.';
    return 'No answer from Expend (no signal?). Reload the page to see whether it was done.';
}

// How many visits are saying their own "no answer" words now (hushVisit): the toaster's catch-all stays quiet for them.
let quiet = 0;
export const saysItsOwnProblems = () => quiet > 0;

/**
 * While a visit says its own problems (a to-do press, a confirm sheet): Inertia's own error screen and the toaster's
 * catch-all "no answer" are held back, and an answer that isn't a page (signed out, a server error) is kept for its
 * words. stop() once the visit has finished; words() says why it got no answer the page could use: the server's own
 * words when it sent some, else the caller's own for that status (own), else the general ones.
 */
export function hushVisit(): { stop: () => void; words: (own?: (status: number) => string | null) => string } {
    let status = 0;
    let said: string | null = null;
    let stopped = false;
    const off = [
        router.on('exception', (e) => {
            e.preventDefault();
        }),
        router.on('invalid', (e) => {
            e.preventDefault();
            status = e.detail.response.status;
            const body = e.detail.response.data as unknown;
            if (body && typeof body === 'object' && typeof (body as { message?: unknown }).message === 'string') {
                said = (body as { message: string }).message || null;
            }
        }),
    ];
    quiet++;
    return {
        stop: () => {
            if (stopped) return;
            stopped = true;
            quiet--;
            off.forEach((s) => s());
        },
        words: (own) => said ?? own?.(status) ?? noAnswerWords(status),
    };
}

/**
 * A post that always ends in words: on success the page comes back with the server's own message (the toaster shows
 * it, a refusal included: "This changed since…"); a refusal of what was sent gives its first reason; and no answer, or
 * an answer that isn't a page (signed out, a server error), is said in words instead of Inertia covering the page.
 */
export function postQuietly(
    url: string,
    data: Record<string, string | number | boolean>,
    on: { problem: (words: string) => void; start?: () => void; finish?: () => void; success?: () => void },
) {
    let answered = false;
    const hush = hushVisit();
    router.post(url, data, {
        preserveScroll: true,
        onStart: () => on.start?.(),
        onSuccess: () => {
            answered = true;
            on.success?.();
        },
        onError: (errors) => {
            answered = true;
            on.problem(Object.values(errors)[0] || 'That wasn’t accepted, so nothing was done.');
        },
        onFinish: (visit) => {
            hush.stop();
            if (!answered && !visit.cancelled && !visit.interrupted) on.problem(hush.words());
            on.finish?.();
        },
    });
}
