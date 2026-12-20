<?php

declare(strict_types=1);

namespace App\Domains\Billing\Listeners;

use App\Domains\Billing\Services\InvoiceService;
use App\Domains\Billing\Services\ProjectInvoiceService;

class InvoiceAcceptanceDeletedListener
{
    /**
     * Create the event listener.
     */
    public function __construct(
        protected InvoiceService $invoiceService,
        protected ProjectInvoiceService $projectInvoiceService,
    )
    {
        //
    }

    /**
     * Handle the event.
     *
     * An acceptance delete is reversible, so the invoice is cancelled rather
     * than destroyed: its number and its payments have to survive, and a
     * restore only has to hand the status back.
     */
    public function handle(object $event): void
    {
        $invoice = $this->invoiceService->findInvoiceById($event->invoiceId);
        if (! $invoice) {
            return;
        }

        // Other acceptances are billed on a project's invoice: only this one leaves it.
        if ($invoice->isProjectOwned() && $event->acceptanceId) {
            $this->projectInvoiceService->detach($invoice, $event->acceptanceId);

            return;
        }

        $this->invoiceService->cancelInvoice($invoice);
    }
}
