/**
 * Stage C's props, as the pages read them: Settings › Integrations › Google and Calendar
 * (CalendarSettingsController::googleProps and props), and what an entry on the calendar page carries (CalendarMonth).
 */

/** What Google lets Expend do: each permission in Settings' words, and the banner after a sign-in from before. */
export interface GoogleAccess {
    connected: boolean;
    /** "Connect Google" before the first connection, "Reconnect Google" after it. */
    button: string;
    scopes: { key: string; words: string; allowed: boolean }[];
    /** Connected before Expend asked for the calendar, with a calendar permission missing. */
    banner: boolean;
    /** Show how to switch on the Calendar and Drive APIs: a permission is still missing, or Google said an API is off. */
    switches: boolean;
}

export interface CalendarSource {
    id: number;
    name: string;
    primary: boolean;
    selected: boolean;
    read_only: boolean;
}

export interface CalendarSettings {
    /** api: read from Google every 15 minutes; ics: the secret address, hourly; off: neither. */
    mode: 'api' | 'ics' | 'off';
    /** The block's first line: how Expend reads your calendar now (the server's words). */
    first_line: string;
    /** "Connect Google" before the first connection, "Reconnect Google" after it. */
    button: string;
    /** The Google sign-in is set up (client id and secret saved under Gmail): there's a button to press. */
    configured: boolean;
    entries: number;
    /** "14:05" today, else "14 Dec, 14:05". */
    checked: string | null;
    /** The last read's trouble, in words, when it didn't work. */
    trouble: string | null;
    can_list: boolean;
    sources: CalendarSource[];
    files: { allowed: boolean; fetched: number; not_shared: number; error: string | null };
    /** connected: Google is connected, so the Expend calendar can be removed from here. */
    own: { on: boolean; allowed: boolean; exists: boolean; ok: boolean; connected: boolean; words: string };
    /** A secret address is saved (never the address itself: it's a secret). */
    feed_saved: boolean;
}

/** Your reply to an invitation (Google's responseStatus). */
export type CalendarReply = 'accepted' | 'tentative' | 'declined' | 'needsAction';

/** A file attached to a calendar entry (Drive). */
export interface CalendarEntryFile {
    title: string;
    status: 'waiting' | 'fetched' | 'not_shared' | 'too_big' | 'skipped' | 'failed' | 'no_access';
    document_id: number | null;
    on_job?: boolean;
    /** Why a skipped file wasn't fetched: not a work entry, a video/audio/folder, or you pressed Not needed. */
    why?: 'not_work' | 'kind' | 'you' | null;
    /** It failed AttachmentFetcher::TRIES times and isn't tried again by itself. */
    given_up?: boolean;
}

/** One version of an entry, as Expend saw it (newest first). */
export interface CalendarEntryVersion {
    seen: string | null;
    date: string;
    /** Its days as a span: "5–6 Dec". */
    when?: string;
    summary: string | null;
    cancelled: boolean;
    reply?: CalendarReply | null;
}
