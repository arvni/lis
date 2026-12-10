<?php

namespace App\Domains\Reception\Adapters;

use App\Domains\Laboratory\Repositories\SectionWorkflowRepository;
use App\Domains\Laboratory\Services\SectionGroupService;
use Illuminate\Database\Eloquent\Collection;

/**
 * This adapter provides a way for the Reception domain to access
 * the Workflow domain without direct coupling.
 */
readonly class WorkflowAdapter
{
    public function __construct(
        private SectionWorkflowRepository $sectionWorkflowRepository,
        private SectionGroupService $sectionGroupService,
    ) {}

    /**
     * Get the workflow section by ID for a specific acceptance item.
     */
    public function getSectionWorkflow(int $method_id, int $sectionId): ?object
    {
        return $this->sectionWorkflowRepository->findBySectionByMethodTestId(
            $sectionId,
            $method_id
        );
    }

    public function getSectionWorkflowByMethodTestAndOrder(int $method_id, int $order): ?object
    {
        return $this->sectionWorkflowRepository->findByOrderByMethodTestId(
            $method_id,
            $order
        );
    }

    public function getPrevSections(int $method_id, int $order): Collection
    {
        return $this->sectionWorkflowRepository->getPrevSections(
            $method_id,
            $order
        );
    }

    /**
     * @return array<int, array{id: int, name: string}> first section of each workflow, keyed by workflow id
     */
    public function firstSectionsByWorkflow(): array
    {
        return $this->sectionWorkflowRepository->firstSectionsByWorkflow();
    }

    /**
     * Ids of the sections the signed-in user may open (the same list as their sections menu).
     *
     * @return list<int>
     */
    public function permittedSectionIds(): array
    {
        [, $sectionIds] = $this->sectionGroupService->getPermittedIds();

        return array_values(array_map('intval', $sectionIds));
    }
}
