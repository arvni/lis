<?php

declare(strict_types=1);

namespace App\Domains\Reception\Adapters;

use App\Domains\Billing\Models\Invoice;
use App\Domains\Reception\Models\Acceptance;
use App\Domains\Billing\Repositories\InvoiceRepository;
use App\Domains\Billing\Services\CardDiscountSyncService;
use App\Domains\Billing\Services\DiscountCardResolver;
use App\Domains\Billing\Services\InvoiceComposer;
use App\Domains\Billing\Services\InvoiceService;
use App\Domains\Billing\Services\PaymentService;
use App\Domains\Billing\Services\ProjectInvoiceService;
use App\Domains\Billing\Services\ProjectService;

class BillingAdapter
{
    public function __construct(
        private InvoiceRepository $invoiceRepository,
        private InvoiceService $invoiceService,
        private InvoiceComposer $invoiceComposer,
        private DiscountCardResolver $cardResolver,
        private CardDiscountSyncService $cardDiscountSyncService,
        private PaymentService $paymentService,
        private ProjectService $projectService,
        private ProjectInvoiceService $projectInvoiceService,
    ) {}

    /** Put the acceptance in a project, move it to another one, or (null) take it out. */
    public function changeAcceptanceProject(Acceptance $acceptance, ?int $projectId): void
    {
        $this->projectService->changeAcceptanceProject($acceptance, $projectId);
    }

    /**
     * Refuse when the acceptance is on a project invoice it can no longer be taken off (paid, on a
     * statement, or with payments above what would be left).
     */
    public function assertCanLeaveProjectInvoice(Acceptance $acceptance): void
    {
        $this->projectInvoiceService->assertCanLeave($acceptance);
    }

    public function getInvoiceNo(Invoice $invoice): string
    {
        return $this->invoiceRepository->getInvoiceNo($invoice);
    }

    public function findInvoiceById(int|string $id): ?Invoice
    {
        return $this->invoiceService->findInvoiceById($id);
    }

    /**
     * Whether the invoice's payments have cleared the minimum-payment bar — the
     * same one that releases a walk-in acceptance from WAITING_FOR_PAYMENT.
     */
    public function hasReachedMinimumPayment(int|string $invoiceId): bool
    {
        $invoice = $this->invoiceService->findInvoiceById($invoiceId);

        return $invoice !== null && $this->paymentService->hasReachedMinimumPayment($invoice);
    }

    /**
     * Whether the invoice's payments cover its full amount — the same rule that
     * marks an invoice PAID.
     */
    public function isInvoiceFullyPaid(int|string $invoiceId): bool
    {
        $invoice = $this->invoiceService->findInvoiceById($invoiceId);

        return $invoice !== null && $invoice->isPaid();
    }

    public function recomposeInvoice(Invoice $invoice, bool $force = false): int
    {
        return $this->invoiceComposer->recompose($invoice, $force);
    }

    /**
     * Look up a scanned or typed discount card and say whether it may be used.
     * Returns a plain array so Reception never handles a Billing model.
     *
     * @return array{valid: bool, reason: string|null, card: array<string, mixed>|null}
     */
    public function resolveDiscountCard(string $code): array
    {
        $verdict = $this->cardResolver->resolve($code);
        $card = $verdict->card;

        return [
            'valid' => $verdict->valid,
            'reason' => $verdict->reason,
            'card' => $verdict->valid && $card ? [
                'id' => $card->id,
                'number' => $card->number,
                'partner' => $card->partner?->name,
                'expires_at' => $card->expires_at?->format('Y-m-d'),
                'usage_limit' => $card->usage_limit,
                'used_count' => $card->used_count,
            ] : null,
        ];
    }

    /**
     * Recalculate the card-sourced discounts on an acceptance from scratch.
     */
    public function syncCardDiscounts(Acceptance $acceptance, ?int $actorId = null): void
    {
        $this->cardDiscountSyncService->sync($acceptance, $actorId);
    }
}
