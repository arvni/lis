<?php

namespace App\Domains\Referrer\Services;

use App\Domains\Referrer\Adapters\BillingAdapter;
use App\Domains\Referrer\DTOs\ReferrerDTO;
use App\Domains\Referrer\Models\Referrer;
use App\Domains\Referrer\Repositories\ReferrerRepository;
use Exception;
use Illuminate\Pagination\LengthAwarePaginator;

class ReferrerService
{
    public function __construct(
        protected ReferrerRepository $referrerRepository,
        protected BillingAdapter $billingAdapter,
    )
    {
    }

    public function listReferrers(array $filters): LengthAwarePaginator
    {
        return $this->referrerRepository->listReferrer($filters);
    }

    public function createReferrer(ReferrerDTO $referrerDTO): Referrer
    {
        return $this->referrerRepository->createReferrer($referrerDTO->toArray());
    }

    public function getReferrerDetails(Referrer $referrer): array
    {
        $referrer->load([
            "projects" => function ($query) {
                $query->withCount("acceptances")->latest()->limit(5);
            },
            "payments" => function ($query) {
                $query->latest()->limit(5);
            },
            "acceptances" => function ($query) {
                $query->latest()->limit(5);
            },
            "referrerOrders" => function ($query) {
                $query->latest()->limit(5);
            },
            "collectRequests" => function ($query) {
                $query->with("sampleCollector")->latest()->limit(5);
            },
            "orderMaterials" => function ($query) {
                $query->with("sampleType")->latest()->limit(5);
            },
        ]);
        $referrer->setRelation("invoices", $this->billingAdapter->latestInvoices($referrer->id, 5));
        return [
            "referrer" => $referrer,
            "referrerOrders" => $referrer->referrerOrders,
            "invoices" => $referrer->invoices,
            "payments" => $referrer->payments,
            "acceptances" => $referrer->acceptances,
        ];
    }

    public function updateReferrer(Referrer $referrer, ReferrerDTO $newReferrerDTO): Referrer
    {

        return $this->referrerRepository->updateReferrer($referrer, $newReferrerDTO->toArray());
    }

    /**
     * @throws Exception
     */
    public function deleteReferrer(Referrer $referrer): void
    {
        if (!$referrer->acceptances()->exists() && !$referrer->referrerOrders()->exists() && !$referrer->projects()->exists()) {
            $this->referrerRepository->deleteReferrer($referrer);
        } else {
            throw new Exception("Referrer has associated acceptances, Orders or Projects.");
        }
    }

    public function getReferrerByEmail(string $idNo): ?Referrer
    {
        return $this->referrerRepository->findReferrerByEmail($idNo);
    }

    public function getReferrerById(int|string $id): ?Referrer
    {
        return $this->referrerRepository->findReferrerById($id);
    }

}
