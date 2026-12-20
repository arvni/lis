<?php

declare(strict_types=1);

namespace App\Domains\Referrer\Adapters;

use App\Domains\Billing\Models\Invoice;
use App\Domains\Billing\Repositories\InvoiceRepository;
use Illuminate\Database\Eloquent\Collection;

/**
 * Adapter that translates between Referrer and Billing domains.
 */
class BillingAdapter
{
    public function __construct(private readonly InvoiceRepository $invoiceRepository) {}

    /**
     * The referrer's latest invoices, those of its projects included.
     *
     * @return Collection<int, Invoice>
     */
    public function latestInvoices(int $referrerId, int $limit): Collection
    {
        return $this->invoiceRepository->latestForReferrer($referrerId, $limit);
    }
}
