<?php

declare(strict_types=1);

namespace App\Domains\Reception\Services;

use App\Domains\Reception\Adapters\WorkflowAdapter;
use App\Domains\Reception\Models\Sample;
use App\Domains\Reception\Repositories\SampleRepository;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Gate;

/**
 * Sample QC by section. A sample waiting for QC belongs to the first section of each of its tests'
 * workflows (where it goes once approved); a user sees and reviews it when they may open one of
 * those sections. Samples going to no section are shown to everyone, so none get stuck.
 * A user with VIEW_ALL_PERMISSION may open every section here, whatever their section access.
 */
class SampleQcService
{
    public const VIEW_ALL_PERMISSION = 'QC.Samples.View All Samples';

    public function __construct(
        private readonly SampleRepository $sampleRepository,
        private readonly WorkflowAdapter $workflowAdapter,
    ) {}

    /**
     * @param  array{section_id?: int|null, search?: string|null, sample_type_id?: int|null, collected_from?: string|null, collected_to?: string|null}  $filters
     * @return array{samples: LengthAwarePaginator, sections: list<array{id: int, name: string}>, sampleTypes: list<array{id: int, name: string}>}
     */
    public function listPending(array $filters = [], int $perPage = 50): array
    {
        $sectionId = $filters['section_id'] ?? null;
        $scope = $this->scope($sectionId);
        $withUnsectioned = $sectionId === null;

        return [
            'samples' => $this->sampleRepository->listPendingQc(
                $scope['visible'],
                $scope['sectioned'],
                $withUnsectioned,
                $filters,
                $perPage,
            ),
            'sections' => $scope['sections'],
            'sampleTypes' => $this->sampleRepository->pendingQcSampleTypes(
                $scope['visible'],
                $scope['sectioned'],
                $withUnsectioned,
            ),
        ];
    }

    /** Whether the signed-in user may approve or reject this sample. */
    public function canReview(Sample $sample): bool
    {
        $scope = $this->scope(null);

        return $this->sampleRepository->pendingQcGoesTo($sample, $scope['visible'], $scope['sectioned'], true);
    }

    /**
     * @return array{visible: list<int>, sectioned: list<int>, sections: list<array{id: int, name: string}>}
     */
    private function scope(?int $sectionId): array
    {
        $firstSections = $this->workflowAdapter->firstSectionsByWorkflow();
        $seesAll = Gate::allows(self::VIEW_ALL_PERMISSION);
        $permitted = $seesAll ? [] : array_flip($this->workflowAdapter->permittedSectionIds());

        $visible = [];
        $sections = [];
        foreach ($firstSections as $workflowId => $section) {
            if (! $seesAll && ! isset($permitted[$section['id']])) {
                continue;
            }
            $sections[$section['id']] = $section;
            if ($sectionId === null || $sectionId === $section['id']) {
                $visible[] = $workflowId;
            }
        }

        usort($sections, fn (array $a, array $b) => strcasecmp($a['name'], $b['name']));

        return [
            'visible' => $visible,
            'sectioned' => array_keys($firstSections),
            'sections' => $sections,
        ];
    }
}
