<?php

namespace Tests\Feature;

use App\Domain\Invoices\InvoiceEmails;
use App\Models\BankTransaction;
use App\Models\ImportBatch;
use App\Models\Invoice;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Stage 6, items E, F (the demo), G, I, L and M (the Inbox toast). The email and "I sent it myself" sheets keep a
 * refusal in themselves, in the server's words; the demo's INV-0004 offers the address its deleted Gmail draft was
 * for; links to a part of another page are Inertia links (so that page scrolls to it); the allocator looks for jobs by
 * the day the money reached the bank; the demo statement's counts are what it holds; the Inbox says the server's
 * words when a save is refused.
 */
class SmallLeftoversTest extends TestCase
{
    use RefreshDatabase;

    private function source(string $path): string
    {
        return preg_replace('/\s+/', ' ', (string) file_get_contents(resource_path("js/{$path}")));
    }

    public function test_the_email_sheets_keep_a_refusal_in_the_sheet_in_the_servers_words(): void
    {
        $sheet = $this->source('components/invoice/send-sheet.tsx');
        // As the confirm sheet does: the toaster leaves the refusal to the sheet, and no answer at all is said too.
        $this->assertStringContainsString('function useSheetPost(open: boolean)', $sheet);
        $this->assertStringContainsString('useFlashClaim((flash) => isOpen.current && !!flash.error && !flash.success && (waiting.current || flash.error === refused.current));', $sheet);
        $this->assertStringContainsString('const hush = hushVisit();', $sheet);
        $this->assertStringContainsString('on.setProblem(withoutLinks(flash.error).text);', $sheet);
        $this->assertStringContainsString('if (!answered && !visit.cancelled && !visit.interrupted) on.setProblem(hush.words());', $sheet);
        // Done closes the sheet only when the server said it was done.
        $this->assertStringNotContainsString('onSuccess: () => onClose()', $sheet);
        $this->assertStringContainsString("{ setBusy, setProblem, onDone: onClose, field: 'to', fallback: 'That didn’t send. Check the address and try again.' }", $sheet);
        $this->assertStringContainsString("{ setBusy, setProblem, onDone: onClose, field: 'on', fallback: 'That wasn’t saved. Try again.' }", $sheet);
        $this->assertSame(3, substr_count($sheet, 'role="alert"'));
        // Refused because sending was switched off meanwhile: the sheet offers the way to turn it on, as the to-do does.
        $this->assertStringContainsString('{problem && issued?.can_email === false && ( <Button variant="outline" className="h-11" asChild> <Link href="/settings/integrations#sending">Turn on email</Link>', $sheet);
    }

    public function test_links_to_a_part_of_another_page_are_inertia_links(): void
    {
        $page = $this->source('pages/invoices/show.tsx');
        $this->assertSame(2, substr_count($page, '<Link className="underline" href="/settings/integrations#gmail">'));
        $this->assertStringContainsString('<Link href={`/clients/${client.id}#terms`}>Set it up…</Link>', $this->source('components/invoice/needs-you.tsx'));
        $this->assertStringContainsString("setWantsTerms(window.location.hash === '#terms');", $this->source('pages/clients/show.tsx'));

        // A plain <a> to a page of this app is left only where a full page load is meant: the quick screen (it works
        // offline), the crash screen's way back, and files (PDFs, exports, documents).
        $allowed = '#^/(quick|todo|inbox|dashboard)\b|/(pdf|file)\b|/export\b#';
        $plain = $kept = [];
        foreach (File::allFiles(resource_path('js')) as $file) {
            if ($file->getExtension() !== 'tsx') {
                continue;
            }
            $code = $file->getContents();
            preg_match_all('/<a\b[^>]*?\shref=(?:"([^"]*)"|\{`([^`]*)`\}|\{([^}]*)\})/s', $code, $m, PREG_SET_ORDER);
            foreach ($m as $hit) {
                $href = $hit[1] !== '' ? $hit[1] : ($hit[2] ?? '');
                if ($href === '' || ! str_starts_with($href, '/')) {
                    continue;
                }
                if (preg_match($allowed, $href) === 1) {
                    $kept[] = $file->getRelativePathname().': '.$href;

                    continue;
                }
                $plain[] = $file->getRelativePathname().': '.$href;
            }
        }
        $this->assertSame([], $plain);
        // (The scan finds them: those left on purpose.)
        $this->assertContains('components/crash-screen.tsx: /dashboard', $kept);
        $this->assertContains('pages/invoices/show.tsx: /invoices/${invoice.id}/pdf', $kept);

        // The item drawer's "Connected to" links: Inertia links, but the quick screen as a full load.
        $drawer = $this->source('components/item-drawer.tsx');
        $this->assertStringContainsString("{l.href && l.href.startsWith('/quick') ? (", $drawer);
        $this->assertStringContainsString('<Link href={l.href} className="inline-flex min-h-10 items-center font-medium underline-offset-2 hover:underline" >', $drawer);
    }

    public function test_the_allocator_looks_for_jobs_by_the_day_the_money_reached_the_bank(): void
    {
        $allocator = $this->source('components/income-allocator.tsx');
        $this->assertStringContainsString('const paidOn = item.posted_on ?? item.date;', $allocator);
        $this->assertStringContainsString("getJson<Owed>('/lookups/owed', { client: client.id, on: paidOn }, stop.signal)", $allocator);
        $this->assertStringContainsString('j.ends_on.slice(0, 4) !== paidOn.slice(0, 4)', $allocator);
        $this->assertStringContainsString('on={paidOn}', $allocator);
        $this->assertStringNotContainsString('item.date', str_replace('item.posted_on ?? item.date', '', $allocator));
        $this->assertStringContainsString('posted_on?: string;', $this->source('types/index.ts'));
        // The Inbox's and the item drawer's job pickers ("still owed") go by the same day, so they agree with the chip.
        $this->assertSame(1, substr_count($this->source('pages/inbox.tsx'), 'on={item.posted_on ?? item.date}'));
        $this->assertSame(2, substr_count($this->source('components/item-drawer.tsx'), 'on={item.posted_on ?? item.date}'));
        foreach (['pages/inbox.tsx', 'components/item-drawer.tsx'] as $file) {
            $this->assertStringNotContainsString('on={item.date}', $this->source($file), $file);
        }
    }

    public function test_the_inbox_says_the_servers_words_when_a_save_is_refused(): void
    {
        $inbox = $this->source('pages/inbox.tsx');
        $this->assertStringNotContainsString("That didn't save. It's back in your queue.", $inbox);
        $this->assertStringContainsString('toast(`${text} It’s back in your queue.`, \'error\', href ? { label: openWords(href), run: () => openLink(href) } : undefined);', $inbox);
        $this->assertStringContainsString('backInQueue(flash.error);', $inbox);
        $this->assertStringContainsString("backInQueue(Object.values(errors)[0] || 'That didn’t save.');", $inbox);
        // Said once: the toaster leaves that refusal to the page.
        $this->assertStringContainsString('useFlashClaim((flash) => {', $inbox);
        $this->assertStringContainsString('if (flash.error === refused.current) {', $inbox);
    }

    public function test_the_demo_offers_the_deleted_drafts_address_and_its_statement_counts_what_it_holds(): void
    {
        $this->seed(DemoSeeder::class);
        $this->actingAs(User::query()->where('email', 'demo@example.com')->firstOrFail());

        // INV-0004: issued, its Gmail draft to the festival's office deleted unsent, no address on it.
        $invoice = Invoice::query()->where('number', 'INV-0004')->sole();
        $this->assertNull($invoice->bill_to_email);
        $addresses = app(InvoiceEmails::class)->addresses($invoice);
        $this->assertContains('office@harbourarts.example', $addresses);
        $this->assertLessThanOrEqual(InvoiceEmails::ADDRESS_CHIPS, count($addresses));
        $page = $this->get("/invoices/{$invoice->id}")->assertOk()->viewData('page');
        $this->assertContains('office@harbourarts.example', json_decode(json_encode($page['props']), true)['issued']['addresses']);

        // Every demo statement says what it holds (its Undo sheet: "Its 9 transactions…", never 0).
        $batches = ImportBatch::query()->orderBy('id')->get();
        $this->assertNotEmpty($batches);
        foreach ($batches as $batch) {
            $held = BankTransaction::withoutGlobalScopes()->where('import_batch_id', $batch->id);
            $this->assertGreaterThan(0, (clone $held)->count(), $batch->original_filename);
            $this->assertSame((clone $held)->count(), (int) $batch->imported_count, $batch->original_filename);
            $this->assertSame(substr((string) (clone $held)->min('posted_on'), 0, 10), $batch->first_date?->format('Y-m-d'), $batch->original_filename);
        }
        $demo = $batches->firstWhere('original_filename', 'starling-demo-income.csv');
        $this->assertSame((int) $demo->imported_count, (int) $demo->row_count);
    }
}
