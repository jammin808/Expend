/**
 * PDF bank statements, as StatementImportController and ImportController send them: what was read from a statement,
 * which account it's for, what's already in Expend, and the waiting list on the Imports page. Words the owner reads
 * (refusals, check notes, reasons) come from the server.
 */

/** What a statement needs next before it can be imported. */
export type StatementNeeds = 'ai_read' | 'cannot' | 'budget' | 'account' | 'check' | 'ready';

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
    /** new: imported on the press; same: already in Expend; maybe: skipped unless ticked; ungrounded: not in the text. */
    state: 'new' | 'same' | 'maybe' | 'ungrounded';
    note: string | null;
    match: StatementMatch | null;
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
    bank: string | null;
    last4: string | null;
    sort_code: string | null;
    period: { start: string | null; end: string | null };
    method: 'text' | 'ai';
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
    account: string | null;
    lines: number;
    check: string | null;
    needs: StatementNeeds;
    error: string | null;
}

export interface WaitingStatements {
    list: WaitingStatement[];
    gaps: string[];
    ai_reads: number;
    about_pence: number;
}

/** A statement as the document page shows it. */
export interface DocumentStatement {
    status: string | null;
    needs: StatementNeeds;
    lines: number;
    period: { start: string | null; end: string | null };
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
    cannot: 'Can’t be imported',
    budget: 'Waiting for AI budget',
    account: 'Choose its account',
    check: 'Doesn’t add up',
    ready: 'Ready to import',
};
