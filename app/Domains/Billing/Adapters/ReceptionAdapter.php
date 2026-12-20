<?php

namespace App\Domains\Billing\Adapters;

use App\Domains\Reception\Models\Acceptance;
use App\Domains\Reception\Models\AcceptanceItem;
use App\Domains\Reception\Repositories\AcceptanceItemRepository;
use App\Domains\Reception\Repositories\ProjectAcceptanceRepository;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as BaseCollection;

/**
 * Adapter that translates between Billing and Reception domains.
 */
class ReceptionAdapter
{
    public function __construct(
        private AcceptanceItemRepository $acceptanceItemRepository,
        private ProjectAcceptanceRepository $projectAcceptanceRepository,
    ) {}

    /** @return Collection<int, Acceptance> */
    public function projectAcceptances(int $projectId, bool $forDisplay = false): Collection
    {
        return $this->projectAcceptanceRepository->forProject($projectId, $forDisplay);
    }

    public function projectHasAcceptances(int $projectId): bool
    {
        return $this->projectAcceptanceRepository->projectHasAny($projectId);
    }

    /** @return LengthAwarePaginator<int, Acceptance> */
    public function acceptancesWithoutProject(int $referrerId, ?string $search, int $perPage): LengthAwarePaginator
    {
        return $this->projectAcceptanceRepository->withoutProject($referrerId, $search, $perPage);
    }

    /**
     * @param  list<int>  $ids
     * @return Collection<int, Acceptance>
     */
    public function lockAcceptances(array $ids): Collection
    {
        return $this->projectAcceptanceRepository->lock($ids);
    }

    /** @param  BaseCollection<int, Acceptance>  $acceptances */
    public function setProject(BaseCollection $acceptances, ?int $projectId): void
    {
        $this->projectAcceptanceRepository->setProject($acceptances, $projectId);
    }

    public function releaseAllFromProject(int $projectId): void
    {
        $this->projectAcceptanceRepository->releaseProject($projectId);
    }

    /** Take one acceptance, or all of them, off an invoice. */
    public function releaseFromInvoice(int $invoiceId, ?int $acceptanceId = null): void
    {
        $this->projectAcceptanceRepository->releaseInvoice($invoiceId, $acceptanceId);
    }

    public function invoiceHasOtherActiveAcceptances(int $invoiceId, int $acceptanceId): bool
    {
        return $this->projectAcceptanceRepository->invoiceHasOthers($invoiceId, $acceptanceId);
    }

    /**
     * @param  list<int>  $ids
     * @return Collection<int, Acceptance>
     */
    public function acceptancesForPrint(array $ids): Collection
    {
        return $this->projectAcceptanceRepository->findWithTrashed($ids);
    }

    /**
     * Non-service acceptance items in the date range, eager-loaded for the daily cash report.
     *
     * @return Collection<int, AcceptanceItem>
     */
    public function acceptanceItemsForCashReport(array $dateRange): Collection
    {
        return $this->acceptanceItemRepository->getForCashReport($dateRange);
    }

    /**
     * Point the given acceptance items at an invoice item.
     */
    public function linkAcceptanceItemsToInvoiceItem(array $ids, int $invoiceItemId): void
    {
        $this->acceptanceItemRepository->linkToInvoiceItem($ids, $invoiceItemId);
    }

    public function findAcceptance(int $id): ?Acceptance
    {
        return Acceptance::query()->withTrashed()->find($id);
    }

    /**
     * An acceptance's items with everything card pricing needs: the test behind
     * each item, so it can be matched against an offer's test list.
     *
     * @return Collection<int, AcceptanceItem>
     */
    public function acceptanceItemsForDiscounting(Acceptance $acceptance): Collection
    {
        return $acceptance->acceptanceItems()
            ->with('methodTest:id,test_id,method_id')
            ->get();
    }

    /**
     * Write back an item's discount total and its discount breakdown.
     *
     * Goes straight to the repository rather than through AcceptanceItemService so
     * it cannot re-trigger the change event that drives the card sync in the first place.
     *
     * @param  array<string, mixed>  $customParameters
     */
    public function writeAcceptanceItemDiscount(AcceptanceItem $item, float $discount, array $customParameters): void
    {
        $this->acceptanceItemRepository->updateAcceptanceItem($item, [
            'discount' => $discount,
            'customParameters' => $customParameters,
        ]);
    }
}
