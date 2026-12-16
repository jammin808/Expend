<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Stage 6, items A (the sheet's side), B, D, H and M (page code only; the phone check drives them in a browser). The
 * confirm sheet has its own words for an answer with none of the server's; an open sheet puts an entry of its own on
 * the browser's history, so the phone's Back closes it even on a page opened by a full load; every tap target is at
 * least 40px tall on a phone (an icon-only one 44x44); while a toast shows at the bottom of a phone's screen, the page
 * gets as much room again at its end; and a sheet's "Discard changes?" says what's lost in general words unless the
 * page has its own.
 */
class PhoneShellTest extends TestCase
{
    private function source(string $path): string
    {
        return preg_replace('/\s+/', ' ', (string) file_get_contents(resource_path("js/{$path}")));
    }

    public function test_the_confirm_sheet_has_its_own_words_for_an_answer_with_none_of_the_servers(): void
    {
        $code = $this->source('components/confirm-sheet.tsx');
        $words = [
            404 => 'That’s no longer there: it may have been removed already. Reload the page to see what’s there now.',
            409 => 'That’s changed since the page loaded. Reload the page and try again.',
            419 => 'This page has been open a long time. Reload it and try again.',
            '401 || status === 403' => 'You’ve been signed out. Sign in again, then try again.',
        ];
        foreach ($words as $status => $said) {
            $this->assertStringContainsString("if (status === {$status}) return '{$said}';", $code);
        }
        $this->assertStringContainsString("if (status >= 500) return 'Something went wrong on Expend’s side. Try again in a minute.'; return null;", $code);
        // No answer at all (status 0, or one these don't cover): the general words, as before.
        $this->assertStringContainsString('say(hush.words(sheetWords));', $code);
        $todo = $this->source('lib/todo.ts');
        $this->assertStringContainsString('words: (own) => said ?? own?.(status) ?? noAnswerWords(status),', $todo);
    }

    public function test_an_open_sheet_has_a_history_entry_of_its_own_that_back_takes_off(): void
    {
        $guard = $this->source('lib/back-guard.ts');
        // The entry: a copy of the page's (Inertia's state with it) at the same address, marked as the sheet's; the
        // page's own entry under it is marked too, so Back to exactly that entry can be told from a longer jump.
        $this->assertStringContainsString("window.history.replaceState({ ...page, __under: entry.id }, '');", $guard);
        $this->assertStringContainsString("window.history.pushState({ ...page, __sheet: entry.id }, '', window.location.href);", $guard);
        // Back takes it off: Inertia never hears it, the sheet closes and the page's own entry gets the page as it is.
        // Further back than that (Back held down for the list of pages): the sheet closes and Inertia shows that page.
        $this->assertStringContainsString('if (top?.on) { top.on = false; if (state?.__under === top.id) { // Back took the sheet\'s entry off: the page\'s own is showing, as it was. e.stopImmediatePropagation(); refresh(); top.back(false); } else { // Further back than the page under it (Back held down): the sheet closes, and Inertia shows that page. top.back(true); } return; }', $guard);
        $this->assertStringContainsString('router.replace({ preserveScroll: true, preserveState: true, deferredProps: undefined }', $guard);
        // Closed another way (Cancel, a tap outside, done): its entry comes off unheard, if it's still the one showing,
        // and what's left ahead of the page is marked as a sheet's copy.
        $this->assertStringContainsString('if (!was) return Promise.resolve(); try {', $guard);
        $this->assertStringContainsString("window.history.replaceState({ ...pageState(), __sheet: entry.id }, ''); } catch { // Not marked: Forward may land on a copy of the page. } return quietly(() => window.history.back()).then(refresh);", $guard);
        $this->assertStringContainsString('const showing = () => entry.on && entries[entries.length - 1] === entry && sameAddress(entry.href, window.location.href);', $guard);
        // A copy left by a sheet that has closed is stepped over: by Forward from its page, the page stays; by Back from
        // a page after it, on to the page it copies.
        $this->assertStringContainsString('if (state?.__sheet !== undefined) {', $guard);
        $this->assertStringContainsString('e.stopImmediatePropagation(); if (sameAddress(from, here)) void quietly(() => window.history.back()); else window.history.back(); return; }', $guard);
        // A visit to another page goes over it: it's no longer the one showing.
        $this->assertStringContainsString("router.on('navigate', (e) => { here = window.location.href || e.detail.page.url; entries.forEach((x) => (x.on = false)); });", $guard);
        // history.go(1) only when the browser wouldn't take the entry.
        $this->assertSame(1, substr_count($guard, 'history.go(1)'));
        $this->assertStringContainsString('if (top?.fallback) { e.stopImmediatePropagation(); void quietly(() => window.history.go(1)); top.back(false); return; }', $guard);
        $this->assertStringContainsString('} catch { entry.fallback = true; }', $guard);
        // Listeners on window run in the order they were added: Back's goes before Inertia's.
        $app = (string) file_get_contents(resource_path('js/app.tsx'));
        $this->assertLessThan(strpos($app, "from '@inertiajs/react'"), strpos($app, "import './lib/back-guard';"));

        // The sheet: Back with nothing changed closes it; with changes it asks first and the entry goes back on, so
        // another Back is Keep editing, never off the page. A longer jump closes it whatever was changed.
        $sheet = $this->source('components/calendar-pick/responsive-sheet.tsx');
        $this->assertStringContainsString('if (far) { setAsking(false); change(false); } else if (asked) { setAsking(false); entry.again(); } else if (changed) { setAsking(true); entry.again(); } else change(false);', $sheet);
        $this->assertStringContainsString('return () => { entry.end(); if (backEntry?.current === entry) backEntry.current = null; };', $sheet);
        $this->assertStringNotContainsString('onBack', $sheet);

        // The confirm sheet's main button: the entry stays on while the press is sent, so Back meanwhile only closes the
        // sheet (the answer then shows as a toast), and the answer takes the entry's place; refused, it goes back on.
        // Back held down past the page while it's sending stops waiting for the answer.
        $code = $this->source('components/confirm-sheet.tsx');
        $this->assertStringContainsString('Promise.resolve() .then(() => (stillWanted() ? send(typed, on) : undefined))', $code);
        $this->assertStringNotContainsString('Promise.resolve(entry.current?.leave())', $code);
        $this->assertStringContainsString('replace: entry.current?.answerReplaces() ?? false,', $code);
        $this->assertStringContainsString('onCancelToken: (token) => (trip.cancel = () => token.cancel()),', $code);
        $this->assertStringContainsString('if (away && !sameAddress(window.location.href, away.from)) away.cancel?.();', $code);
        $this->assertStringContainsString('answered = true; // Answered: nothing left to stop, wherever the answer went. trip.cancel = null;', $code);
        $this->assertStringContainsString('setProblem(words); if (stillWanted()) entry.current?.again();', $code);
        $this->assertStringContainsString('closeOnBack backEntry={entry}', $code);
        // A press that leaves for a full page load (the Add expense screen) takes the entry off first.
        $this->assertStringContainsString("await on.leave(); window.location.assign('/quick');", $this->source('components/user-menu-content.tsx'));

        // Nothing else listens for Back on its own any more.
        foreach (File::allFiles(resource_path('js')) as $file) {
            if ($file->getRelativePathname() === 'lib/back-guard.ts') {
                continue;
            }
            $this->assertStringNotContainsString('history.go(1)', $file->getContents(), $file->getRelativePathname());
            $this->assertStringNotContainsString("from '@/lib/back-guard'; onBack", $file->getContents(), $file->getRelativePathname());
        }
    }

    public function test_every_tap_target_is_big_enough_on_a_phone(): void
    {
        // The shared parts: buttons (icon-only 44x44), inputs, selects, the menu, the search box, <details> headings.
        $button = $this->source('components/ui/button.tsx');
        $this->assertStringContainsString("default: 'h-10 px-4 py-2 max-md:min-h-10',", $button);
        $this->assertStringContainsString("sm: 'h-9 rounded-md px-3 max-md:min-h-10',", $button);
        $this->assertStringContainsString("icon: 'h-10 w-10 max-md:min-h-11 max-md:min-w-11',", $button);
        $this->assertStringContainsString('max-md:min-h-10', $this->source('components/ui/input.tsx'));
        $this->assertStringContainsString('max-md:min-h-10', $this->source('components/native-select.tsx'));
        $this->assertStringContainsString('className="max-md:h-10"', $this->source('components/app-sidebar.tsx'));
        $this->assertStringContainsString('h-10 w-full rounded-md border pr-2 pl-8 text-sm md:h-9', $this->source('components/global-search.tsx'));
        $css = preg_replace('/\s+/', ' ', (string) file_get_contents(resource_path('css/app.css')));
        $this->assertStringContainsString('@media (width < 48rem) { summary { min-height: 2.5rem; align-content: center; } }', $css);
        // The "?" by a payment: 44x44 on a phone.
        $this->assertStringContainsString('p-3 max-md:-m-3.5 max-md:p-3.5', $this->source('components/explain.tsx'));
        // The check badge's pill stays small inside a 40px button.
        $badge = $this->source('components/check-badge.tsx');
        $this->assertStringContainsString('className="inline-flex min-h-10 items-center md:min-h-0" > <span className={cn(\'inline-flex items-center gap-1 rounded-full', $badge);

        // No plain <select> on a page is under 40px tall on a phone.
        foreach (File::allFiles(resource_path('js')) as $file) {
            $code = preg_replace('/\s+/', ' ', $file->getContents());
            preg_match_all('/<select\b[^>]*?className="([^"]*)"/', $code, $m);
            foreach ($m[1] as $classes) {
                $this->assertMatchesRegularExpression('/\b(h-1[0-9]|h-10|max-md:min-h-10)\b/', $classes, $file->getRelativePathname().': '.$classes);
            }
        }

        // The pages the sweep found (cji-s6-shots/B2/taps-before.txt): each now has a phone size.
        $pages = [
            'pages/dashboard.tsx' => 'inline-flex min-h-10 items-center text-sm underline underline-offset-2 md:min-h-0',
            'pages/intel/proposals.tsx' => '<Link href={p.href} className="inline-flex min-h-10 items-center hover:underline md:min-h-0">',
            'pages/inbox.tsx' => 'flex size-10 items-center justify-center rounded-full max-md:size-11',
            'pages/years/index.tsx' => 'inline-flex min-h-10 items-center text-lg font-semibold hover:underline md:min-h-0',
            'pages/planning.tsx' => "const inputClass = 'border-input bg-background h-10 w-full rounded-md border px-3 text-sm md:h-9';",
            'pages/connections.tsx' => "'rounded-full border px-2.5 py-1 text-xs max-md:min-h-10',",
            'pages/mileage/index.tsx' => 'inline-flex min-h-10 items-center text-xs underline underline-offset-2 md:min-h-0',
            'pages/accounts/index.tsx' => 'mt-2 inline-flex min-h-10 items-center rounded-md border px-3 py-1.5 text-sm font-medium md:min-h-0',
            'pages/travel/index.tsx' => "'rounded-full border px-3 py-1 max-md:min-h-10', show === 'open'",
            'pages/opportunities/index.tsx' => "'rounded-full border px-3 py-1 max-md:min-h-10',",
            'pages/tax-guide.tsx' => 'mt-2 h-10 w-full max-w-sm rounded-md border px-3 text-sm md:h-9',
            'pages/setup.tsx' => 'flex min-h-10 items-center gap-2 rounded-lg border px-3 py-2 text-sm',
            'pages/settings/ledger.tsx' => 'flex min-h-10 items-center gap-2 self-end pb-2 text-sm md:min-h-0',
            'pages/settings/integrations.tsx' => 'flex min-h-10 items-center gap-2 self-end pb-2 text-sm md:min-h-0',
            'pages/settings/rules.tsx' => 'flex min-h-10 items-center gap-2 text-xs md:min-h-0',
            'components/appearance-tabs.tsx' => "'flex items-center rounded-md px-3.5 py-1.5 transition-colors max-md:min-h-10',",
        ];
        foreach ($pages as $path => $needle) {
            $this->assertStringContainsString($needle, $this->source($path), $path);
        }
    }

    public function test_a_toast_on_a_phone_gives_the_page_room_to_scroll_its_last_button_clear(): void
    {
        $toaster = $this->source('components/toaster.tsx');
        // The toaster says how tall its toasts at the bottom of a phone's screen are (0 once they've gone).
        $this->assertStringContainsString('const showingAtBottom = mobile && !up && toasts.length > 0;', $toaster);
        $this->assertStringContainsString('const measure = () => setToastRoom(Math.ceil(el.getBoundingClientRect().height) + 8);', $toaster);
        $this->assertStringContainsString('return () => { sizes?.disconnect(); setToastRoom(0); };', $toaster);
        // The room grows at once and shrinks only out of view, so nothing jumps when a toast goes.
        $this->assertStringContainsString('if (wanted >= room) { if (wanted !== room) setRoom(wanted); return; }', $toaster);
        $this->assertStringContainsString('if (!e.isIntersecting) setRoom(want.current);', $toaster);
        $this->assertStringContainsString('<div ref={el} data-toast-room className="shrink-0 md:hidden" style={{ height: room }} aria-hidden="true" />', $toaster);
        // At the end of every signed-in page, under the + button's room.
        $layout = $this->source('layouts/app/app-sidebar-layout.tsx');
        $this->assertLessThan(strpos($layout, '<ToastRoom />'), strpos($layout, '<div className="h-20 shrink-0 md:hidden" aria-hidden="true" />'));
        $this->assertStringContainsString('export function setToastRoom(px: number)', $this->source('lib/bottom-room.ts'));
    }

    public function test_discard_changes_says_whats_lost_in_general_words_unless_the_page_has_its_own(): void
    {
        $sheet = $this->source('components/calendar-pick/responsive-sheet.tsx');
        $this->assertStringContainsString("discardNote = 'What you changed here is lost.',", $sheet);
        $this->assertStringNotContainsString('picked days', strtolower($sheet));
        $this->assertStringContainsString("export const PICKED_DAYS_KEPT = 'Your picked days are kept. What you changed here is lost.';", $this->source('components/calendar-pick/pick-review.tsx'));
        // The calendar's own sheets (the review of picked days) keep their words.
        $this->assertStringContainsString('discardNote={PICKED_DAYS_KEPT}', $this->source('components/calendar-pick/job-day-picker.tsx'));
        $this->assertStringContainsString('discardNote={PICKED_DAYS_KEPT}', $this->source('pages/jobs/calendar.tsx'));
    }
}
