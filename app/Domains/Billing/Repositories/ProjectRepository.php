<?php

declare(strict_types=1);

namespace App\Domains\Billing\Repositories;

use App\Domains\Billing\Enums\InvoiceStatus;
use App\Domains\Billing\Enums\ProjectStatus;
use App\Domains\Billing\Models\Project;
use App\Domains\Shared\Traits\LogsUserActivity;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

class ProjectRepository
{
    use LogsUserActivity;

    private const SORTABLE = ['id', 'name', 'status', 'reference_no', 'created_at'];

    /**
     * @param  array<string, mixed>  $queryData
     * @return LengthAwarePaginator<int, Project>
     */
    public function listProjects(array $queryData): LengthAwarePaginator
    {
        $query = Project::query()->withCount([
            'acceptances',
            'acceptances as invoiced_count' => fn (Builder $q) => $q->whereNotNull('invoice_id'),
            'invoices' => fn (Builder $q) => $q->where('invoices.status', '!=', InvoiceStatus::CANCELED->value),
        ]);

        $filters = $queryData['filters'] ?? [];
        if (! empty($filters['search'])) {
            $query->search((string) $filters['search']);
        }
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['referrer_id'])) {
            $query->where('referrer_id', $filters['referrer_id']);
        }

        $field = $queryData['sort']['field'] ?? 'id';
        $query->orderBy(
            in_array($field, self::SORTABLE, true) ? $field : 'id',
            ($queryData['sort']['sort'] ?? 'desc') === 'asc' ? 'asc' : 'desc',
        );

        return $query->paginate((int) ($queryData['pageSize'] ?? 10));
    }

    /**
     * Open projects to choose from; an acceptance can only join one of its own referrer's.
     *
     * @return Collection<int, Project>
     */
    public function listOpenForSelect(int $referrerId, ?string $search): Collection
    {
        return Project::query()
            ->withOnly([])
            ->where('referrer_id', $referrerId)
            ->where('status', ProjectStatus::OPEN->value)
            ->when($search, fn (Builder $q) => $q->where('name', 'like', "%$search%"))
            ->orderBy('name')
            ->limit(25)
            ->get();
    }

    public function find(int $id): ?Project
    {
        return Project::query()->find($id);
    }

    /** Read the project and hold it for the rest of the transaction, so two users can't bill it at once. */
    public function lock(int $id): Project
    {
        return Project::query()->lockForUpdate()->findOrFail($id);
    }

    /** @param  array<string, mixed>  $data */
    public function create(array $data): Project
    {
        $project = Project::query()->create($data);
        $this->logCreated($project);

        return $project;
    }

    /** @param  array<string, mixed>  $data */
    public function update(Project $project, array $data): Project
    {
        $project->fill($data);
        if ($project->isDirty()) {
            $project->save();
            $this->logUpdated($project);
        }

        return $project;
    }

    public function delete(Project $project): void
    {
        $project->delete();
        $this->logDeleted($project);
    }

    public function hasInvoices(Project $project, bool $activeOnly = false): bool
    {
        return $project->invoices()
            ->when($activeOnly, fn (Builder $q) => $q->where('status', '!=', InvoiceStatus::CANCELED->value))
            ->exists();
    }
}
