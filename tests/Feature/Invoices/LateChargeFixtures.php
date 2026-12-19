<?php

namespace Tests\Feature\Invoices;

use App\Models\Client;
use App\Models\Invoice;
use App\Models\WorkJob;
use Carbon\CarbonImmutable;

/**
 * Shared by the late-payment charge tests (stage T1): an invoice to Acme Events (a business, 30 days' terms) for a
 * given amount, issued and sent on a given day, so its due date (the relevant day) is 30 days later. Generic names.
 * Uses InvoiceEmailFixtures (set up first).
 */
trait LateChargeFixtures
{
    private int $lateJobs = 0;

    /** Acme Events, a business with 30 days' terms (or as given). */
    protected function acme(array $extra = []): Client
    {
        return $this->client($extra + ['client_type' => 'business', 'payment_terms_days' => 30]);
    }

    /** An invoice for $pence issued and sent on $issued (due 30 days later), with no Gmail conversation. */
    protected function lateInvoice(int $pence, string $issued, array $client = []): Invoice
    {
        $this->acme($client);
        $on = CarbonImmutable::parse($issued);
        // Issued that day (Expend issues an invoice as of today).
        $this->travelTo($issued.' 09:00:00');
        $job = $this->job('Hall rig '.(++$this->lateJobs), ['fee_pence' => $pence, 'starts_on' => $on->subDays(3)->format('Y-m-d'),
            'ends_on' => $on->subDays(2)->format('Y-m-d'), 'po_number' => null], po: false);
        $invoice = $this->issuedInvoice($job, $issued);
        $invoice->forceFill(['sent_at' => $issued.' 10:00:00'])->save();

        return $invoice->fresh();
    }

    protected function jobOf(Invoice $invoice): WorkJob
    {
        return WorkJob::query()->findOrFail($invoice->work_job_id);
    }
}
