/** What tapping a timeline row opens: the item drawer, another page, or a place on the Details tab. */
export interface TimelineOpen {
    drawer?: { source: 'bank' | 'manual'; id: number };
    href?: string;
    tab?: 'details';
    anchor?: string;
}

/**
 * A timeline row's button: each posts to an existing endpoint (a to-do press carries its fingerprint, a Link the job the
 * item was on when it was offered: none), or opens.
 */
export type TimelineAction =
    | { kind: 'link_calendar'; label: string; key: string; date: string; seen_job_id: number | null }
    | { kind: 'link_travel'; label: string; id: number; seen_job_id: number | null }
    | { kind: 'find_accept'; label: string; id: number }
    | { kind: 'find_reject'; label: string; id: number }
    | { kind: 'find_decide'; label: string; id: number }
    | { kind: 'todo'; label: string; code: string; id: string; fp: string | null }
    | { kind: 'open'; label: string; href?: string; tab?: 'details'; anchor?: string };

export type TimelineKind =
    | 'calendar'
    | 'day'
    | 'document'
    | 'mention'
    | 'travel'
    | 'money'
    | 'invoice'
    | 'email'
    | 'mileage'
    | 'find'
    | 'arrival'
    | 'mail'
    | 'po_request'
    | 'missing';

/** One dated row of a job's timeline (Jobs\JobTimeline). */
export interface TimelineRow {
    key: string;
    kind: TimelineKind;
    /** Which sort of its kind, for its icon: a stay or journey's kind (hotel, rail…), an invoice row's step (issued,
     * sent, due, paid), how a document arrived (gmail, email, upload…). */
    sub: string | null;
    /** Y-m-d, in UK time. */
    date: string;
    /** H:i, when it has one. */
    time: string | null;
    title: string;
    detail: string | null;
    amount_minor: number | null;
    currency: string | null;
    /** The amount is money in (+) or out (−), as the job's lines show it; otherwise it's shown as it is. */
    signed: boolean;
    /** Who linked it: "linked by you", "found by Expend"; on a missing row, when its snooze ends. */
    by: string | null;
    state: 'linked' | 'possible' | 'missing' | 'snoozed' | null;
    /** A missing row: amber (to do), or grey (not yet, snoozed, or couldn't check). */
    level?: 'amber' | 'grey';
    open: TimelineOpen | null;
    /** The ref "Why?" explains (tx:, exp:, cal:, doc:, travel:), when it was linked automatically or by AI. */
    why: string | null;
    actions: TimelineAction[];
}

/** The job page's Timeline tab: loaded only when the tab opens. */
export interface JobTimeline {
    rows: TimelineRow[];
    /** What's expected but missing, by the to-do list's own rules. */
    missing: TimelineRow[];
    /** How many older rows were left out (0: none). Rows with buttons and what's missing are never left out. */
    cut: number;
    /** Today in the UK (Y-m-d), as the server saw it. */
    today: string;
}
