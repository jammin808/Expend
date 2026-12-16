<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Stage 5 items 2 and 3 (page code only). The browser's own pop-ups (confirm, prompt, alert) are gone: each "are you
 * sure?" is the app's confirm sheet (askFirst), which sends the same request as before and says a refusal in the
 * sheet. Toasts sit above whatever is held along the bottom of a phone screen (--bottom-room), and the round + button
 * hides while days are picked on the calendar's pick bar.
 */
class NoBrowserPopupsTest extends TestCase
{
    /** @return array<string, string> path => source, for every front-end file */
    private function sources(): array
    {
        $out = [];
        foreach (File::allFiles(resource_path('js')) as $file) {
            if (in_array($file->getExtension(), ['ts', 'tsx', 'js', 'jsx'], true)) {
                $out[$file->getRelativePathname()] = $file->getContents();
            }
        }

        return $out;
    }

    private function source(string $path): string
    {
        return preg_replace('/\s+/', ' ', (string) file_get_contents(resource_path("js/{$path}")));
    }

    public function test_no_front_end_file_uses_the_browsers_pop_ups(): void
    {
        $sources = $this->sources();
        $this->assertGreaterThan(100, count($sources));
        foreach ($sources as $path => $code) {
            $this->assertDoesNotMatchRegularExpression('/\b(window|globalThis|self)\s*\.\s*(confirm|prompt|alert)\b/', $code, $path);
            // A bare call; a method of something else (installPrompt.prompt()) and words in names (askConfirm) are fine.
            $this->assertDoesNotMatchRegularExpression('/(?<![.\w$])(confirm|prompt|alert)\s*\(/', $code, $path);
        }
    }

    public function test_each_former_pop_up_asks_in_the_sheet_and_sends_what_it_sent_before(): void
    {
        $calls = [
            'pages/jobs/finder.tsx' => ["title: 'Not a job?'", "field: { kind: 'textarea', label: 'A note, if you like', maxLength: 250 }",
                'send: (note, on) => router.post(`/jobs/finder/${c.id}/dismiss`, { note }, { preserveScroll: true, ...on })'],
            'pages/opportunities/show.tsx' => ["title: what === 'decline' ? 'You said no?' : 'Not work?'", "field: { kind: 'textarea', label: 'A note, if you like', maxLength: 500 }",
                'send: (note, on) => router.post(`/opportunities/${o.id}/${what}`, { note }, { preserveScroll: true, ...on })'],
            'pages/settings/rules.tsx' => ["title: 'Undo this rule?'", 'destructive: true',
                'send: (_, on) => router.post(`/rules/${r.id}/undo`, {}, { preserveScroll: true, ...on })'],
            'pages/settings/integrations.tsx' => ["title: 'Import from a date'", "kind: 'date'",
                "send: (from, on) => router.post('/settings/starling/sync', { from }, { preserveScroll: true, ...on })"],
            'pages/imports/index.tsx' => ["label: 'Why? (kept in the audit log)', required: true", "'Undo this import?'", "'Restore this import?'",
                "'Accept this statement?'", "'Discard this statement?'",
                'send: (reason, on) => router.post(`/imports/${b.id}/${action}`, { reason }, { preserveScroll: true, ...on })'],
            'pages/mileage/index.tsx' => ["title: 'Remove this trip?'", 'destructive: true',
                'send: (_, on) => router.delete(`/mileage/${t.id}`, { preserveScroll: true, ...on })'],
            'pages/documents/show.tsx' => ["title: 'Delete this document?'", 'destructive: true',
                'send: (_, on) => router.delete(`/documents/${d.id}`, { ...on })'],
        ];
        foreach ($calls as $path => $expected) {
            $code = $this->source($path);
            $this->assertStringContainsString("import { askFirst } from '@/components/confirm-sheet';", $code, $path);
            $this->assertStringContainsString('askFirst({', $code, $path);
            foreach ($expected as $text) {
                $this->assertStringContainsString($text, $code, "{$path}: {$text}");
            }
        }

        // The sheet is in the app's layout, next to the toaster, so it stays up while the page behind it reloads.
        $layout = $this->source('layouts/app/app-sidebar-layout.tsx');
        $this->assertStringContainsString('<QuickAddButton /> <Toaster /> {/* "Are you sure?" sheets (askFirst), instead of the browser\'s own pop-ups. */} <ConfirmHost />', $layout);
    }

    public function test_log_out_asks_once_about_expenses_still_on_the_phone(): void
    {
        $code = $this->source('components/user-menu-content.tsx');
        $this->assertStringContainsString("title: one ? '1 expense is still on this phone' : `\${waiting} expenses are still on this phone`", $code);
        // "Send" is only for what can be sent (waiting); one that needs finishing (needs you, shared) is said and offered
        // to finish, never counted as sent.
        $this->assertStringContainsString('const ready = c.waiting; const unfinished = c.needs_you + c.shared;', $code);
        $this->assertStringContainsString('...(ready > 0 ? [send] : []), ...(unfinished > 0 ? [finish] : []),', $code);
        // Finished on the Add expense screen (a full page load): the sheet's history entry comes off first.
        $this->assertStringContainsString("label: unfinished === 1 ? 'Finish it first' : `Finish the \${unfinished} first`, send: async (_: string, on: SheetVisit) => { await on.leave(); window.location.assign('/quick'); },", $code);
        foreach (['`Send ${it} now, then log out`', '`Keep ${it} for next time and log out`', '`Delete ${it} from this phone and log out`', "cancel: 'Cancel, stay logged in'"] as $label) {
            $this->assertStringContainsString($label, $code);
        }
        // The same calls as before for each choice: send first (then log out keeping nothing back), keep, or delete;
        // after sending, Cancel pressed meanwhile stays logged in, and what couldn't be sent keeps the sheet open.
        $this->assertStringContainsString("?.flush({ reset: true, from: 'logout' }) .catch(() => null); if (!on.stillWanted()) return;", $code);
        $this->assertStringContainsString('if (left > 0) { throw new Refused(', $code);
        $this->assertStringContainsString('await leave(false, on);', $code);
        $this->assertStringContainsString('send: (_: string, on: SheetVisit) => leave(false, on)', $code);
        $this->assertStringContainsString('destructive: true, send: (_: string, on: SheetVisit) => leave(true, on)', $code);
        $this->assertStringContainsString("await clearOnSignOut(deleteWaiting).catch(() => {}); // Cancel pressed meanwhile: stay logged in. if (on && !on.stillWanted()) return; router.post(route('logout'), {}, on);", $code);
        // Nothing waiting: straight out, no sheet.
        $this->assertStringContainsString('if (waiting === 0) return leave(false);', $code);
        $this->assertStringContainsString('export async function onPhone(): Promise<Counts>', $this->source('lib/quick.ts'));
        // The sheet opens once the menu has gone: Cancel gives focus back to the menu's button.
        $this->assertStringContainsString('void logOut(focusTarget(e.currentTarget as Element));', $code);
    }

    public function test_the_confirm_sheet_waits_for_the_answer_and_says_a_refusal_in_the_sheet(): void
    {
        $code = $this->source('components/confirm-sheet.tsx');
        $this->assertStringContainsString('<ResponsiveSheet', $code);
        $this->assertStringContainsString('discardNote="What you put in here is lost."', $code);
        // A double tap (or a tap while it's sending) sends it once.
        $this->assertStringContainsString('if (!ask || pressing.current) return;', $code);
        // A refusal in the page's message, a refusal of what was sent, or no answer: said in the sheet (role=alert),
        // which stays open; the toaster doesn't say it as well.
        $this->assertStringContainsString('if (flash?.error && !flash.success) { refused.current = flash.error; if (isOpen.current) say(withoutLinks(flash.error).text); return; } close();', $code);
        // Said in the sheet while it's open (its Back entry goes back on); a toast once it has closed.
        $this->assertStringContainsString("const say = (words: string) => { if (!isOpen.current) return toast(words, 'error'); setProblem(words); if (stillWanted()) entry.current?.again(); };", $code);
        $this->assertStringContainsString("say(Object.values(errors)[0] || 'That wasn’t accepted, so nothing was done.')", $code);
        // An error page with no words of the server's: the sheet's own words for its status (sheetWords).
        $this->assertStringContainsString('if (!answered && !visit.cancelled && !visit.interrupted) say(hush.words(sheetWords));', $code);
        $this->assertStringContainsString('useFlashClaim((flash) => isOpen.current && !!flash.error && !flash.success && (waiting.current || flash.error === refused.current));', $code);
        $this->assertSame(2, substr_count($code, 'role="alert"'));
        // A press that waits first (log out) hears whether the sheet was closed meanwhile; one refused before asking the
        // server says why in the sheet.
        $this->assertStringContainsString('const stillWanted = () => isOpen.current && opening.current === mine;', $code);
        $this->assertStringContainsString('() => !stillWanted() && done(),', $code);
        $this->assertStringContainsString("say(e instanceof Refused ? e.message : 'That didn’t work. Try again.')", $code);
        // Nothing typed or pasted is cut off (no maxLength on the box): the count says, and the check refuses it.
        $this->assertStringNotContainsString('maxLength={', $code);
        $this->assertStringContainsString('if (field.maxLength && value.length > field.maxLength) return `That’s too long: ${field.maxLength} characters at most.`;', $code);
        // The page's own words for a date come before the general ones ("Pick a day after 1 January 2015.").
        $this->assertMatchesRegularExpression('/const own = field\.check\?\.\(value\); if \(own\) return own; if \(field\.kind === \'date\'\) \{ if \(field\.min/', $code);
        $this->assertStringContainsString('className="h-11 dark:[color-scheme:dark]"', $code);
        // Back closes it (asking first when something's typed), and focus goes back to the button that asked.
        $this->assertStringContainsString('closeOnBack backEntry={entry} onCloseAutoFocus={giveFocusBack}', $code);
        $sheet = $this->source('components/calendar-pick/responsive-sheet.tsx');
        $this->assertStringContainsString('if (!open || !closeOnBack) return; const entry = sheetEntry((far) => {', $sheet);
        // Listeners on window run in the order they were added, so Back's is added before Inertia's (which would load the
        // page before): app.tsx imports it first. An open sheet has a history entry of its own that Back takes off
        // (PhoneShellTest has the rest).
        $guard = $this->source('lib/back-guard.ts');
        $this->assertStringContainsString("window.history.pushState({ ...page, __sheet: entry.id }, '', window.location.href);", $guard);
        $this->assertStringContainsString('if (state?.__under === top.id) { // Back took the sheet\'s entry off: the page\'s own is showing, as it was. e.stopImmediatePropagation();', $guard);
        $app = (string) file_get_contents(resource_path('js/app.tsx'));
        $this->assertLessThan(strpos($app, "from '@inertiajs/react'"), strpos($app, "import './lib/back-guard';"));
        // A long file name quoted in it wraps.
        $this->assertStringContainsString('text-muted-foreground mt-1 text-sm [overflow-wrap:anywhere]', $sheet);
        // 44px buttons.
        $this->assertStringContainsString("className={cn('min-h-11', several ? 'h-auto w-full py-2 whitespace-normal' : 'h-11 flex-1')}", $code);
        $this->assertStringContainsString("<Button variant=\"ghost\" className={cn('h-11', several && 'w-full')} onClick={close}>", $code);
    }

    public function test_toasts_and_the_plus_button_keep_clear_of_bottom_bars(): void
    {
        $toaster = $this->source('components/toaster.tsx');
        $this->assertStringContainsString('bottom-[calc(max(var(--bottom-room,0px),env(safe-area-inset-bottom))_+_0.5rem)]', $toaster);
        $this->assertStringContainsString('aria-live="polite"', $toaster);
        $this->assertMatchesRegularExpression('/<button type="button" aria-label="Dismiss" className="[^"]*\bsize-11\b[^"]*" onClick=\{\(\) => remove\(t\.id\)\} ?>/', $toaster);

        // What's held along the bottom says so: the + button, sheet footers, the pick bar and each page's sticky bar.
        $this->assertStringContainsString('const bar = useBottomBar<HTMLAnchorElement>();', $this->source('components/quick-add-button.tsx'));
        $this->assertStringContainsString('const hidden = usePlusHidden();', $this->source('components/quick-add-button.tsx'));
        $this->assertStringContainsString("if (hidden || url === '/quick'", $this->source('components/quick-add-button.tsx'));
        $sheet = $this->source('components/calendar-pick/responsive-sheet.tsx');
        $this->assertStringContainsString('ref={bar} data-bottom-bar', $sheet);
        // A tap on a toast (Undo, Dismiss) leaves an open sheet, drawer or plain dialog as it is.
        $this->assertStringContainsString('if (onToast(e.target)) { e.preventDefault(); return; }', $sheet);
        foreach (['components/ui/dialog.tsx', 'components/ui/sheet.tsx'] as $path) {
            $this->assertStringContainsString('onInteractOutside={(e) => { if (onToast(e.target)) e.preventDefault(); else onInteractOutside?.(e); }}', $this->source($path), $path);
        }
        // While a plain dialog is open (centred, its buttons anywhere), a phone's toasts show at the top instead.
        $this->assertStringContainsString('<ToastsAtTop /> {children}', $this->source('components/ui/dialog.tsx'));
        $this->assertStringContainsString('const up = useToastsUp();', $toaster);
        $this->assertStringContainsString("? 'top-[calc(env(safe-area-inset-top)_+_0.5rem)]'", $toaster);
        // The calendar's pick bar has no room for the + button in its corner: the + hides while days are picked.
        $pickBar = $this->source('components/calendar-pick/pick-bar.tsx');
        $this->assertStringContainsString('const bar = useBottomBar<HTMLDivElement>(!inSheet && n > 0);', $pickBar);
        // With only "Cleared… Undo" left, the + is back and the line keeps clear of its corner.
        $this->assertStringContainsString("!inSheet && n === 0 && 'max-md:pr-[88px]'", $pickBar);
        foreach (['pages/jobs/show.tsx' => 'ref={nextStep} data-bottom-bar', 'pages/invoices/show.tsx' => 'ref={totalBar} data-bottom-bar',
            'components/income-allocator.tsx' => 'ref={footer} data-bottom-bar', 'pages/assistant.tsx' => 'ref={askBar} data-bottom-bar'] as $path => $mark) {
            $this->assertStringContainsString($mark, $this->source($path), $path);
        }
        // The allocator's footer rests on the drawer's bottom edge, over its padding, so no row shows under it.
        $this->assertStringContainsString('sticky -bottom-4 ', $this->source('components/income-allocator.tsx'));
        $room = $this->source('lib/bottom-room.ts');
        $this->assertStringContainsString("document.documentElement.style.setProperty('--bottom-room', `\${Math.max(0, Math.ceil(h - top))}px`);", $room);
    }

    public function test_the_sheets_words_fit_a_phone(): void
    {
        // A long file name wraps on the document's page (and in "Delete this document?").
        $this->assertStringContainsString('<span className="min-w-0 [overflow-wrap:anywhere]">{d.subject ?? d.name}</span>', $this->source('pages/documents/show.tsx'));
        // One transaction is "it", several "they".
        $imports = $this->source('pages/imports/index.tsx');
        foreach (["'Its 1 transaction stops counting. It’s kept, and the import can be restored.'", '`Its ${b.imported} transactions stop counting. They’re kept, and the import can be restored.`',
            "'Its 1 transaction counts again, with your decision on it.'", '`Its ${b.imported} transactions count again, with your decisions on them.`'] as $words) {
            $this->assertStringContainsString($words, $imports);
        }
        // A destructive button's words read at 4.5:1 or more: red 600 in both themes.
        $css = (string) file_get_contents(resource_path('css/app.css'));
        $this->assertSame(2, substr_count($css, '--destructive: hsl(0, 72.2%, 50.6%);'));
        // A reminder for an invoice with no address says so and offers the client's addresses, as the invoice's does.
        $this->assertStringContainsString("const noAddress = !(invoice.bill_to_email ?? '').trim() && !invoice.sent_to;", $this->source('components/invoice/send-sheet.tsx'));
    }
}
