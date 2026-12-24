/**
 * PDF bank and credit card statements, as StatementImportController and ImportController send them: what was read from a statement,
 * which account it's for, what's already in Expend, and the waiting list on the Imports page. Words the owner reads
 * (refusals, check notes, reasons) come from the server.
 */

/**
 * What a statement needs next before it can be imported. direction: you to say money in or out on lines the text
 * couldn't tell; covered: nothing, you said it's all in Expend already.
 */
export type StatementNeeds = 'ai_read' | 'direction' | 'cannot' | 'budget' | 'account' | 'check' | 'ready' | 'covered';

/** Which way a line's money went. On a card, money in is a payment or refund and money out is spending. */
export type StatementDirection = 'in' | 'out';

/** A bank's statement, or a credit card's (its balances are what you owe: positive owed, negative in credit). */
export type StatementKind = 'bank' | 'credit_card';

export interface StatementMatch {
    id: number;
    description: string;
    date: string;
    amount_pence: number;
    /** Where it came from: its file's name, or Starling. */
    source: string;
    /** For a "maybe": how many days apart the two dates are. */
    days?: number;
}

export interface StatementLineRow {
    index: number;
    date: string;
    description: string;
    amount_pence: number;
    balance_pence: number | null;
    page: number | null;
    /** A card line's second date (the day it went through), where its statement prints two. */
    posted: string | null;
    /** new: imported on the press; same: already in Expend; maybe: skipped unless ticked; ungrounded: not in the text. */
    state: 'new' | 'same' | 'maybe' | 'ungrounded';
    note: string | null;
    match: StatementMatch | null;
    /** The line's key (its date, words and amount), kept through a re-read: what a choice of money in or out is saved by. */
    key: string;
    /** The text couldn't tell whether this was money in or out, and you haven't said. */
    unsure: boolean;
    /** Your choice of money in or out, where you made one (it can be changed until the statement is imported). */
    direction: StatementDirection | null;
    /** Where the statement's balances settle it: the way that makes it add up. Only a suggestion. */
    suggest: StatementDirection | null;
}

export interface StatementAccountChoice {
    id: number;
    name: string;
    provider: string | null;
    last4: string | null;
    why: string | null;
}

export interface StatementPreview {
    ok: boolean;
    status: 'read' | 'partial' | 'needs_ai' | 'waiting_budget' | 'failed';
    error: string | null;
    refusal: string | null;
    kind: StatementKind;
    bank: string | null;
    last4: string | null;
    sort_code: string | null;
    period: { start: string | null; end: string | null };
    method: 'text' | 'ai';
    /** For a card, the previous and new balance owed (positive owed). */
    opening: number | null;
    closing: number | null;
    check: { status: 'passed' | 'failed' | 'not_available'; notes: string | null };
    account: { chosen: number | null; reason: string | null; by: string | null; list: StatementAccountChoice[]; selected: number | null };
    counts: { new: number; same: number; maybe: number; ungrounded: number; missing: number; locked: number; held: number };
    lines: StatementLineRow[];
    /** In Expend for this account and period, but not on this statement. */
    missing: StatementMatch[];
    plan_hash: string;
    cost_usd: number | null;
    /** Is this the right account? Warnings in words (same bank, lines already in another account); Import stays allowed. */
    warnings: string[];
    /** Your other open accounts at the statement's bank: adding a new account asks first while there are any. */
    same_bank: { id: number; name: string }[];
    /** How many of its lines are already in each of your other accounts. */
    elsewhere: { account_id: number; name: string; count: number }[];
    /** How many lines still need you to say money in or out. */
    unsure: number;
    /** You said everything on it is already in Expend ("mark it done"). */
    covered: { at: string; account: string | null } | null;
    needs: StatementNeeds;
    dismissed: boolean;
    /** Taken off the waiting list (it can't be imported from PDF). */
    hidden: boolean;
}

export interface StatementPageProps {
    document: { id: number; name: string; kind: string };
    statement: StatementPreview | null;
    /** Whether it reads like a statement (or you said it is one). */
    looks: boolean;
    batch: { id: number; status: string; account: string | null; imported: number; duplicates: number; at: string } | null;
    ai: { allowed: boolean; about_pence: number };
    providers: string[];
}

/** One statement on the Imports page's waiting list. */
export interface WaitingStatement {
    document_id: number;
    name: string;
    period: { start: string | null; end: string | null };
    bank: string | null;
    last4: string | null;
    kind: StatementKind;
    account: string | null;
    lines: number;
    check: string | null;
    needs: StatementNeeds;
    error: string | null;
}

/** A statement you said is already all in Expend. */
export interface DoneStatement {
    document_id: number;
    name: string;
    period: { start: string | null; end: string | null };
    account: string | null;
    at: string;
}

export interface WaitingStatements {
    list: WaitingStatement[];
    gaps: string[];
    ai_reads: number;
    about_pence: number;
    done: DoneStatement[];
}

/** A statement as the document page shows it. */
export interface DocumentStatement {
    status: string | null;
    kind: StatementKind;
    needs: StatementNeeds;
    lines: number;
    period: { start: string | null; end: string | null };
    /** You said everything on it is already in Expend. */
    covered: { at: string; account: string | null } | null;
    batch: { id: number; status: string; account: string | null; imported: number; at: string } | null;
}

/** "1–30 Apr 2024", "29 Mar – 28 Apr 2024", or null. */
export function statementPeriod(p: { start: string | null; end: string | null }): string | null {
    if (!p.start || !p.end) return null;
    const a = new Date(p.start + 'T12:00:00Z');
    const b = new Date(p.end + 'T12:00:00Z');
    const month = (d: Date) => d.toLocaleDateString('en-GB', { month: 'short', timeZone: 'UTC' });
    if (a.getUTCFullYear() === b.getUTCFullYear() && a.getUTCMonth() === b.getUTCMonth()) {
        return `${a.getUTCDate()}–${b.getUTCDate()} ${month(b)} ${b.getUTCFullYear()}`;
    }
    if (a.getUTCFullYear() === b.getUTCFullYear()) {
        return `${a.getUTCDate()} ${month(a)} – ${b.getUTCDate()} ${month(b)} ${b.getUTCFullYear()}`;
    }
    return `${a.getUTCDate()} ${month(a)} ${a.getUTCFullYear()} – ${b.getUTCDate()} ${month(b)} ${b.getUTCFullYear()}`;
}

/** What a statement needs next, in words. */
export const needsWords: Record<StatementNeeds, string> = {
    ai_read: 'Needs an AI read',
    direction: 'Say money in or out',
    cannot: 'Can’t be imported',
    budget: 'Waiting for AI budget',
    account: 'Choose its account',
    check: 'Doesn’t add up',
    ready: 'Ready to import',
    covered: 'Already in Expend',
};
