<?php

namespace Tests\Feature\Invoices;

use App\Domain\Invoices\InvoiceEmails;
use App\Domain\Invoices\InvoiceMailer;
use App\Domain\Invoices\LateCharges;
use App\Domain\Todo\Fingerprints;
use App\Domain\Todo\TodoActions;
use App\Mail\InvoiceEmail as InvoiceMail;
use App\Models\Invoice;
use App\Models\InvoiceEmail;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Stage T1 test 15: without Gmail, the reminder Expend emails itself carries the ticked charges as the same paragraph,
 * frozen on its row; a one-tap press (the to-do list, Telegram) never sends one; and an email queued before the
 * charges existed still loads and sends.
 */
class LateClaimReminderMailerTest extends TestCase
{
    use InvoiceEmailFixtures;
    use LateChargeFixtures;
    use RefreshDatabase;

    private Invoice $invoice;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->setUpInvoiceEmails();
        Setting::put('gmail_scopes', []);
        Setting::put('mail_method', 'server');
        Mail::fake();
        // £1,350.00 due 2 November 2026, looked at on 12 December: £87.38 on top.
        $this->invoice = $this->lateInvoice(135000, '2026-10-03');
        $this->travelTo('2026-12-12 10:00:00');
        $this->assertFalse(InvoiceEmails::canUse());
    }

    private function tick(): void
    {
        LateCharges::tick($this->invoice->fresh(), true, (string) Fingerprints::of(LateCharges::CODE, (string) $this->invoice->id));
    }

    public function test_the_emailed_reminder_carries_the_paragraph(): void
    {
        $this->tick();
        // The send sheet posts the mark of the charges it showed (the page's late_charges.paragraph_fp).
        $fp = LateCharges::fingerprint(LateCharges::forReminder($this->invoice->fresh()), $this->invoice->fresh());
        $this->from("/invoices/{$this->invoice->id}")->post("/invoices/{$this->invoice->id}/send", ['to' => 'accounts@acme.example.test', 'reminder' => true, 'late_fp' => $fp])
            ->assertSessionHas('success');

        $row = InvoiceEmail::query()->where('kind', 'reminder')->sole();
        $this->assertSame(['mailer', 135000, 1738, 43, 7000, '11.75', '2026-11-03', '2026-12-12'],
            [$row->route, $row->late_owed_minor, $row->late_interest_minor, $row->late_daily_minor, $row->late_fixed_minor, $row->late_rate,
                $row->late_from->format('Y-m-d'), $row->late_to->format('Y-m-d')]);
        $paragraph = 'As this invoice is now 40 days overdue, I’m claiming statutory interest and compensation under the Late Payment of Commercial Debts (Interest) Act 1998:'
            .' interest of £17.38 up to 12 December 2026 (11.75% a year, simple; 43p a day until it’s paid), and a fixed sum of £70.00. That’s £87.38 on top of the £1,350.00 still due.';
        Mail::assertQueued(InvoiceMail::class, function (InvoiceMail $mail) use ($paragraph) {
            $html = (string) $mail->content()->htmlString;

            return $mail->reminder && $mail->late !== null && str_contains($html, '<p>'.e($paragraph).'</p>')
                && strpos($html, e($paragraph)) < strpos($html, 'If it’s already been paid');
        });
    }

    public function test_a_one_tap_press_never_sends_a_reminder_with_charges(): void
    {
        $this->tick();
        $words = app(TodoActions::class)->run('inv_chase', (string) $this->invoice->id, null, Fingerprints::of('inv_chase', (string) $this->invoice->id));
        $this->assertSame('No reminder was sent: it asks for late-payment charges, so send it from the invoice’s page, where you can read it first.', $words);
        Mail::assertNothingQueued();
        $this->assertSame(0, InvoiceEmail::query()->where('kind', 'reminder')->count());
        $this->assertSame(0, (int) $this->invoice->fresh()->reminder_count);

        // Without a tick, the one tap sends as before.
        LateCharges::tick($this->invoice->fresh(), false, (string) Fingerprints::of(LateCharges::CODE, (string) $this->invoice->id));
        app(InvoiceMailer::class)->send($this->invoice->fresh(), null, true, once: true);
        Mail::assertQueued(InvoiceMail::class, fn (InvoiceMail $m) => $m->reminder && $m->late === null);
        $this->assertNull(InvoiceEmail::query()->where('kind', 'reminder')->sole()->late_rate);
    }

    public function test_an_email_queued_before_the_charges_existed_still_sends(): void
    {
        $mail = new InvoiceMail($this->invoice->fresh(), true, [], now()->toIso8601String(), 'inv1@expend.example.test');
        // As a release before this one queued it: no $late property at all.
        $old = serialize($mail);
        $old = str_replace('s:4:"late";N;', '', $old, $removed);
        $this->assertSame(1, $removed);
        $old = (string) preg_replace_callback('/^O:(\d+):"([^"]+)":(\d+):/', fn ($m) => 'O:'.$m[1].':"'.$m[2].'":'.((int) $m[3] - 1).':', $old);

        $loaded = unserialize($old);
        $this->assertInstanceOf(InvoiceMail::class, $loaded);
        $this->assertNull($loaded->late);
        $html = (string) $loaded->content()->htmlString;
        $this->assertStringContainsString('A reminder that invoice INV-', $html);
        $this->assertStringNotContainsString('statutory interest', $html);
    }
}
