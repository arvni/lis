<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Billing;

use App\Domains\Billing\Models\Project;
use App\Domains\Billing\Services\ProjectService;
use App\Http\Controllers\Controller;
use App\Http\Resources\ListResource;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/** Open projects of one referrer, for the project field on an acceptance. */
class ListProjectsController extends Controller
{
    public function __construct(private readonly ProjectService $projectService) {}

    public function __invoke(Request $request): AnonymousResourceCollection
    {
        $this->authorize('select', Project::class);

        return ListResource::collection(
            $this->projectService->listOpenForSelect(
                $request->integer('referrer_id'),
                $request->string('search')->toString() ?: null,
            )
        );
    }
}
