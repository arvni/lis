<?php

declare(strict_types=1);

namespace App\Http\Controllers\Billing;

use App\Domains\Billing\Models\Project;
use App\Domains\Billing\Requests\ProjectAcceptancesRequest;
use App\Domains\Billing\Services\ProjectService;
use App\Domains\Reception\Models\Acceptance;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;

class ProjectAcceptanceController extends Controller
{
    public function __construct(private readonly ProjectService $projectService) {}

    public function store(ProjectAcceptancesRequest $request, Project $project): RedirectResponse
    {
        $this->authorize('update', $project);
        $ids = $request->acceptanceIds();
        $this->projectService->addAcceptances($project, $ids);

        return back()->with(['success' => true, 'status' => count($ids).' acceptance(s) added to the project.']);
    }

    public function destroy(Project $project, Acceptance $acceptance): RedirectResponse
    {
        $this->authorize('update', $project);
        if ($acceptance->invoice_id) {
            $this->authorize('editInvoiced', Acceptance::class);
        }
        $this->projectService->removeAcceptance($project, $acceptance);

        return back()->with(['success' => true, 'status' => "Acceptance #{$acceptance->id} removed from the project."]);
    }
}
