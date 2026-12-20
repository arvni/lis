<?php

declare(strict_types=1);

namespace App\Domains\Reception\Repositories;

use App\Domains\Reception\Enums\AcceptanceStatus;
use App\Domains\Reception\Models\Acceptance;
use App\Domains\Shared\Traits\LogsUserActivity;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as BaseCollection;

/** Acceptances seen from the project (and project invoice) they belong to. */
class ProjectAcceptanceRepository
{
    use LogsUserActivity;

    /** @return Collection<int, Acceptance> */
    public function forProject(int $projectId, bool $forDisplay = false): Collection
    {
        return Acceptance::query()
            ->where('project_id', $projectId)
            ->when($forDisplay, fn (Builder $q) => $q->with(['patient:id,fullName,idNo', 'acceptanceItems.test']))
            ->orderBy('id')
            ->get();
    }

    /** Deleted acceptances count too: they can be restored, and come back into their project. */
    public function projectHasAny(int $projectId): bool
    {
        return Acceptance::query()->withTrashed()->where('project_id', $projectId)->exists();
    }

    /**
     * Acceptances of the referrer that are free to join a project.
     *
     * @return LengthAwarePaginator<int, Acceptance>
     */
    public function withoutProject(int $referrerId, ?string $search, int $perPage): LengthAwarePaginator
    {
        $query = Acceptance::query()
            ->with('patient:id,fullName,idNo')
            ->where('referrer_id', $referrerId)
            ->whereNull('project_id')
            ->whereNull('invoice_id')
            ->where('status', '!=', AcceptanceStatus::CANCELLED->value);
        if ($search !== null) {
            $query->search($search);
        }

        return $query->orderByDesc('id')->paginate($perPage);
    }

    /**
     * Read the acceptances as they are now and hold them for the rest of the transaction.
     *
     * @param  list<int>  $ids
     * @return Collection<int, Acceptance>
     */
    public function lock(array $ids): Collection
    {
        return Acceptance::query()->whereKey($ids)->orderBy('id')->lockForUpdate()->get();
    }

    /** @param  BaseCollection<int, Acceptance>  $acceptances */
    public function setProject(BaseCollection $acceptances, ?int $projectId): void
    {
        foreach ($acceptances as $acceptance) {
            $this->save($acceptance, ['project_id' => $projectId]);
        }
    }

    /** Deleted ones as well, so a later restore brings back an ordinary acceptance. */
    public function releaseProject(int $projectId): void
    {
        $this->setProject(Acceptance::query()->withTrashed()->where('project_id', $projectId)->get(), null);
    }

    /** Take one acceptance, or all of them, off the invoice. */
    public function releaseInvoice(int $invoiceId, ?int $acceptanceId = null): void
    {
        $acceptances = Acceptance::query()->withTrashed()
            ->where('invoice_id', $invoiceId)
            ->when($acceptanceId, fn (Builder $q) => $q->whereKey($acceptanceId))
            ->get();
        foreach ($acceptances as $acceptance) {
            $this->save($acceptance, ['invoice_id' => null]);
        }
    }

    public function invoiceHasOthers(int $invoiceId, int $acceptanceId): bool
    {
        return Acceptance::query()
            ->where('invoice_id', $invoiceId)
            ->whereKeyNot($acceptanceId)
            ->where('status', '!=', AcceptanceStatus::CANCELLED->value)
            ->exists();
    }

    /**
     * @param  list<int>  $ids
     * @return Collection<int, Acceptance>
     */
    public function findWithTrashed(array $ids): Collection
    {
        return Acceptance::query()->withTrashed()->whereKey($ids)->get(['id', 'patient_id', 'out_patient']);
    }

    /** @param  array<string, mixed>  $data */
    private function save(Acceptance $acceptance, array $data): void
    {
        $acceptance->fill($data);
        if ($acceptance->isDirty()) {
            $acceptance->save();
            $this->logUpdated($acceptance);
        }
    }
}
