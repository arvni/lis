<?php

declare(strict_types=1);

namespace App\Domains\Billing\Listeners;

use App\Domains\Billing\Services\InvoiceService;
use App\Domains\Billing\Services\ProjectInvoiceService;

class CancelInvoiceOnAcceptanceCancelledListener
{
    public function __construct(
        protected InvoiceService $invoiceService,
        protected ProjectInvoiceService $projectInvoiceService,
    )
    {
    }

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
