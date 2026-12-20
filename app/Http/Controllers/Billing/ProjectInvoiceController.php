<?php

declare(strict_types=1);

namespace App\Http\Controllers\Billing;

use App\Domains\Billing\Models\Invoice;
use App\Domains\Billing\Models\Project;
use App\Domains\Billing\Requests\ProjectAcceptancesRequest;
use App\Domains\Billing\Services\ProjectService;
use App\Domains\Reception\Models\Acceptance;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;

class ProjectInvoiceController extends Controller
{
    public function __construct(private readonly ProjectService $projectService) {}

    /** Generate a new invoice for the selected acceptances. */
    public function store(ProjectAcceptancesRequest $request, Project $project): RedirectResponse
    {
        $this->authorize('view', $project);
        $this->authorize('create', Invoice::class);
        $ids = $request->acceptanceIds();
        $invoice = $this->projectService->generateInvoice($project, $ids, (int) auth()->id());

        return back()->with([
            'success' => true,
            'status' => 'Invoice created for '.count($ids).' acceptance(s).',
            'created_invoice_id' => $invoice->id,
        ]);
    }

    /** Add the selected acceptances to an invoice that can still change. */
    public function addAcceptances(ProjectAcceptancesRequest $request, Project $project, Invoice $invoice): RedirectResponse
    {
        $this->authorize('view', $project);
        $this->authorize('update', $invoice);
        $ids = $request->acceptanceIds();
        $this->projectService->addToInvoice($project, $invoice, $ids);

        return back()->with(['success' => true, 'status' => count($ids).' acceptance(s) added to the invoice.']);
    }

    public function removeAcceptance(Project $project, Invoice $invoice, Acceptance $acceptance): RedirectResponse
    {
        $this->authorize('view', $project);
        $this->authorize('update', $invoice);
        $this->authorize('editInvoiced', Acceptance::class);
        $this->projectService->removeFromInvoice($project, $invoice, $acceptance);

        return back()->with(['success' => true, 'status' => "Acceptance #{$acceptance->id} taken off the invoice."]);
    }
}
