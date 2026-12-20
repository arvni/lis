<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Billing;

use App\Domains\Billing\Models\Project;
use App\Domains\Billing\Services\ProjectService;
use App\Domains\Reception\Models\Acceptance;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Acceptances of the project's referrer that could be added to it. */
class ListProjectAvailableAcceptancesController extends Controller
{
    public function __construct(private readonly ProjectService $projectService) {}

    public function __invoke(Request $request, Project $project): JsonResponse
    {
        $this->authorize('update', $project);
        $page = $this->projectService->availableAcceptances($project, $request->string('search')->toString() ?: null);

        return response()->json([
            'data' => collect($page->items())->map(fn (Acceptance $acceptance) => [
                'id' => $acceptance->id,
                'patient_name' => $acceptance->patient?->fullName,
                'patient_id_no' => $acceptance->patient?->idNo,
                'reference_code' => $acceptance->referenceCode,
                'status' => $acceptance->status->value,
                'created_at' => $acceptance->created_at,
            ]),
            'total' => $page->total(),
        ]);
    }
}
