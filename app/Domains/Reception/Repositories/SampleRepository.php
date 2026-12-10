<?php

declare(strict_types=1);

namespace App\Domains\Reception\Repositories;

use App\Domains\Reception\Events\SampleCollectedEvent;
use App\Domains\Reception\Models\Sample;
use App\Domains\Shared\Traits\LogsUserActivity;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Arr;

class SampleRepository
{
    use LogsUserActivity;

    public function listSamples(array $queryData): LengthAwarePaginator
    {
        $query = Sample::with([
            'acceptanceItems.test',
            'acceptanceItems.method',
            'sampleType',
            'patient:id,fullName,idNo',
            'qcApprovedBy:id,name',
        ]);
        if (isset($queryData['filters'])) {
            $this->applyFilters($query, $queryData['filters']);
        }
        if (isset($queryData['sort'])) {
            $query->orderBy($queryData['sort']['field'] ?? 'id', $queryData['sort']['sort'] ?? 'asc');
        }

        return $query->paginate($queryData['pageSize'] ?? 10);
    }

    /**
     * Samples awaiting QC review, newest first, with the relations the QC list
     * screen renders.
     */
    /**
     * @param  list<int>  $visibleWorkflowIds  workflows whose samples are listed
     * @param  list<int>  $sectionedWorkflowIds  every workflow that has a first section
     * @param  bool  $withUnsectioned  also list samples going to no section
     * @param  array{search?: string|null, sample_type_id?: int|null, collected_from?: string|null, collected_to?: string|null}  $filters
     */
    public function listPendingQc(array $visibleWorkflowIds, array $sectionedWorkflowIds, bool $withUnsectioned, array $filters = [], int $perPage = 50): LengthAwarePaginator
    {
        return Sample::where('qc_status', 'pending')
            ->tap(fn (Builder $query) => $this->goingToWorkflows($query, $visibleWorkflowIds, $sectionedWorkflowIds, $withUnsectioned))
            ->tap(fn (Builder $query) => $this->applyQcFilters($query, $filters))
            ->with([
                'sampler:id,name',
                'sampleType:id,name',
                'patient:id,fullName,idNo',
                'activeAcceptanceItems.acceptance:id,referenceCode',
                'activeAcceptanceItems.test' => fn ($q) => $q->select('tests.id', 'tests.name'),
            ])
            ->latest()
            ->paginate($perPage)
            ->withQueryString();
    }

    /**
     * Hydrate a sample with the patient and its active acceptance items
     * (method + test) for the barcode view.
     */
    public function loadForBarcodeView(Sample $sample): Sample
    {
        return $sample->load([
            'patient',
            'acceptanceItems' => function ($q) {
                $q->wherePivot('active', true);
                $q->with('method.test');
            },
        ]);
    }

    public function updateBarcode(Sample $sample, string $barcode): Sample
    {
        $sample->update(['barcode' => $barcode]);
        $this->logUpdated($sample);

        return $sample;
    }

    public function listSampleBarcodes(array $filters): Collection
    {
        $query = Sample::query()
            ->with([
                'patient',
                'acceptanceItems' => function ($q) use ($filters) {
                    $q->wherePivot('active', true);
                    if (isset($filters['acceptance_id'])) {
                        $q->where('acceptance_id', $filters['acceptance_id']);
                    }
                    $q->with('test', 'method.test');
                },
            ]);
        $this->applyFilters($query, $filters);

        return $query->get();
    }

    public function creatSample(array $sampleData): Sample
    {
        $sample = Sample::query()->create([
            'barcode' => $sampleData['barcode'],
            'sample_type_id' => $sampleData['sample_type_id'],
            'status' => 'sampled',
            'collection_date' => isset($sampleData['collection_date']) ? Carbon::parse($sampleData['collection_date']) : Carbon::now(),
            'sampler_id' => auth()->id(),
            'patient_id' => $sampleData['patient_id'],
            'received_at' => isset($sampleData['received_at']) ? Carbon::parse($sampleData['received_at']) : Carbon::now(),
            'collect_request_id' => $sampleData['collect_request_id'] ?? null,
        ]);
        $this->syncAcceptanceItems($sample, collect((array) $sampleData['acceptance_items'])->pluck('id')->unique()->toArray());
        $this->logCreated($sample);

        return $sample;
    }

    public function updateSample(Sample $sample, array $sampleData): Sample
    {
        $sample->fill(Arr::except($sampleData, 'acceptance_items'));
        if ($sample->isDirty()) {
            $sample->save();
            $this->logUpdated($sample);
        }
        $this->syncAcceptanceItems($sample, $sampleData['acceptance_items']);

        return $sample;
    }

    public function deleteSample(Sample $sample): void
    {
        $sample->delete();
        $this->logDeleted($sample);

    }

    public function findSampleById(int|string $id): ?Sample
    {
        return Sample::find($id);
    }

    public function syncAcceptanceItems(Sample $sample, array $acceptanceItems): void
    {
        $sample->acceptanceItems()->sync($acceptanceItems);
        foreach ($acceptanceItems as $acceptanceItem) {
            SampleCollectedEvent::dispatch($acceptanceItem, $sample->barcode, $sample->id);
        }
    }

    public function findActiveSample(array $acceptanceItemIds, int|string $patientId, int|string $sampleType): ?Sample
    {
        return Sample::whereHas('acceptanceItems', fn ($q) => $q->whereIn('acceptance_items.id', $acceptanceItemIds)
            ->where('active', true))
            ->where('patient_id', $patientId)
            ->where('sample_type_id', $sampleType)
            ->first();
    }

    public function findDeactivatedSample(array $acceptanceItemIds, int|string $patientId, int|string $sampleType): ?Sample
    {
        return Sample::whereHas('acceptanceItems', fn ($q) => $q->whereIn('acceptance_items.id', $acceptanceItemIds)
            ->where('active', false))
            ->where('patient_id', $patientId)
            ->where('sample_type_id', $sampleType)
            ->latest()
            ->first();
    }

    public function findSampleByBarcode(string $barcode): ?Sample
    {
        return Sample::where('barcode', $barcode)->first();
    }

    /**
     * @param  Builder<Sample>  $query
     */
    /**
     * The sample types among the samples listPendingQc() would list (before its own filters), by name.
     *
     * @param  list<int>  $visibleWorkflowIds
     * @param  list<int>  $sectionedWorkflowIds
     * @return list<array{id: int, name: string}>
     */
    public function pendingQcSampleTypes(array $visibleWorkflowIds, array $sectionedWorkflowIds, bool $withUnsectioned): array
    {
        return Sample::where('qc_status', 'pending')
            ->tap(fn (Builder $query) => $this->goingToWorkflows($query, $visibleWorkflowIds, $sectionedWorkflowIds, $withUnsectioned))
            ->whereNotNull('sample_type_id')
            ->distinct()
            ->with('sampleType:id,name')
            ->get(['sample_type_id'])
            ->pluck('sampleType')
            ->filter()
            ->map(fn ($type) => ['id' => (int) $type->id, 'name' => (string) $type->name])
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
            ->values()
            ->all();
    }

    /**
     * Whether a pending-QC sample is one listPendingQc() would list with the same arguments.
     *
     * @param  list<int>  $visibleWorkflowIds
     * @param  list<int>  $sectionedWorkflowIds
     */
    public function pendingQcGoesTo(Sample $sample, array $visibleWorkflowIds, array $sectionedWorkflowIds, bool $withUnsectioned): bool
    {
        return Sample::whereKey($sample->getKey())
            ->tap(fn (Builder $query) => $this->goingToWorkflows($query, $visibleWorkflowIds, $sectionedWorkflowIds, $withUnsectioned))
            ->exists();
    }

    /**
     * Samples with an active item whose method's workflow is visible; with $withUnsectioned, also
     * those with an item whose method has no workflow, or a workflow with no first section.
     *
     * @param  list<int>  $visibleWorkflowIds
     * @param  list<int>  $sectionedWorkflowIds
     */
    private function goingToWorkflows(Builder $query, array $visibleWorkflowIds, array $sectionedWorkflowIds, bool $withUnsectioned): void
    {
        $query->whereHas('activeAcceptanceItems.method', function (Builder $method) use ($visibleWorkflowIds, $sectionedWorkflowIds, $withUnsectioned) {
            $method->where(function (Builder $q) use ($visibleWorkflowIds, $sectionedWorkflowIds, $withUnsectioned) {
                $q->whereIn('methods.workflow_id', $visibleWorkflowIds);
                if ($withUnsectioned) {
                    $q->orWhereNull('methods.workflow_id')
                        ->orWhereNotIn('methods.workflow_id', $sectionedWorkflowIds);
                }
            });
        });
    }

    /**
     * The QC page's own filters: search (barcode, patient name or ID), sample type, collection dates.
     *
     * @param  Builder<Sample>  $query
     * @param  array{search?: string|null, sample_type_id?: int|null, collected_from?: string|null, collected_to?: string|null}  $filters
     */
    private function applyQcFilters(Builder $query, array $filters): void
    {
        if (! empty($filters['search'])) {
            $query->search($filters['search']);
        }
        if (! empty($filters['sample_type_id'])) {
            $query->where('sample_type_id', $filters['sample_type_id']);
        }
        if (! empty($filters['collected_from'])) {
            $query->where('collection_date', '>=', Carbon::parse($filters['collected_from'])->startOfDay());
        }
        if (! empty($filters['collected_to'])) {
            $query->where('collection_date', '<=', Carbon::parse($filters['collected_to'])->endOfDay());
        }
    }

    /**
     * @param  Builder<Sample>  $query
     * @param  array<string, mixed>  $filters
     */
    private function applyFilters(Builder $query, array $filters): void
    {
        if (isset($filters['search'])) {
            $query->search($filters['search']);
        }
        if (isset($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (isset($filters['patient_id'])) {
            $query->where('patient_id', $filters['patient_id']);
        }
        if (isset($filters['acceptance_id'])) {
            $query->whereHas('acceptanceItems', fn ($q) => $q->where('acceptance_id', $filters['acceptance_id']));
        }
        if (isset($filters['sample_type_id'])) {
            $query->where('sample_type_id', $filters['sample_type_id']);
        }
        if (isset($filters['qc_status']) && $filters['qc_status'] !== '') {
            $query->where('qc_status', $filters['qc_status']);
        }
    }
}
