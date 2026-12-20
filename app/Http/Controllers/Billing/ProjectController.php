<?php

declare(strict_types=1);

namespace App\Http\Controllers\Billing;

use App\Domains\Billing\DTOs\ProjectDTO;
use App\Domains\Billing\Models\Invoice;
use App\Domains\Billing\Models\Project;
use App\Domains\Billing\Requests\StoreProjectRequest;
use App\Domains\Billing\Requests\UpdateProjectRequest;
use App\Domains\Billing\Services\ProjectService;
use App\Domains\Reception\Models\Acceptance;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class ProjectController extends Controller
{
    public function __construct(private readonly ProjectService $projectService)
    {
        $this->middleware('indexProvider')->only('index');
    }

    public function index(Request $request): Response
    {
        $this->authorize('viewAny', Project::class);
        $requestInputs = $request->only(['filters', 'sort', 'pageSize']);

        return Inertia::render('Project/Index', [
            'projects' => $this->projectService->listProjects($requestInputs),
            'requestInputs' => $requestInputs,
            'canCreate' => Gate::allows('create', Project::class),
            'canView' => Gate::allows('view', Project::class),
            'canEdit' => Gate::allows('update', Project::class),
            'canDelete' => Gate::allows('delete', Project::class),
        ]);
    }

    public function store(StoreProjectRequest $request): RedirectResponse
    {
        $project = $this->projectService->createProject(
            ProjectDTO::fromArray($request->validated()),
            (int) auth()->id(),
        );

        return redirect()->route(Gate::allows('view', $project) ? 'projects.show' : 'projects.index', $project)
            ->with(['success' => true, 'status' => "$project->name created successfully."]);
    }

    public function show(Project $project): Response
    {
        $this->authorize('view', $project);
        $canViewFinancials = Gate::allows('viewFinancials', new Acceptance);

        return Inertia::render('Project/Show', [
            'project' => $project->load('creator:id,name'),
            ...$this->projectService->loadForShow($project, $canViewFinancials),
            'canViewFinancials' => $canViewFinancials,
            'canEdit' => Gate::allows('update', $project),
            'canGenerateInvoice' => Gate::allows('create', Invoice::class),
            'canEditInvoice' => Gate::allows('update', new Invoice),
            'canViewInvoice' => Gate::allows('view', new Invoice),
            'canEditInvoiced' => Gate::allows('editInvoiced', Acceptance::class),
        ]);
    }

    public function update(UpdateProjectRequest $request, Project $project): RedirectResponse
    {
        $this->projectService->updateProject($project, ProjectDTO::fromArray($request->validated()));

        return back()->with(['success' => true, 'status' => 'Project updated successfully.']);
    }

    public function destroy(Project $project): RedirectResponse
    {
        $this->authorize('delete', $project);
        $this->projectService->deleteProject($project);

        return redirect()->route('projects.index')
            ->with(['success' => true, 'status' => "$project->name deleted successfully."]);
    }

    public function close(Project $project): RedirectResponse
    {
        $this->authorize('update', $project);
        $this->projectService->closeProject($project);

        return back()->with(['success' => true, 'status' => 'Project closed.']);
    }

    public function reopen(Project $project): RedirectResponse
    {
        $this->authorize('update', $project);
        $this->projectService->reopenProject($project);

        return back()->with(['success' => true, 'status' => 'Project reopened.']);
    }

    public function cancel(Project $project): RedirectResponse
    {
        $this->authorize('update', $project);
        $this->projectService->cancelProject($project);

        return back()->with(['success' => true, 'status' => 'Project cancelled. Its acceptances follow their TAT again.']);
    }
}
