<?php

namespace App\Http\Controllers\Billing;

use App\Domains\Billing\DTOs\InvoiceDTO;
use App\Domains\Billing\Enums\InvoiceStatus;
use App\Domains\Billing\Events\InvoiceAcceptanceUpdateEvent;
use App\Domains\Billing\Models\Invoice;
use App\Domains\Billing\Requests\StoreInvoiceRequest;
use App\Domains\Billing\Requests\UpdateInvoiceRequest;
use App\Domains\Billing\Services\InvoiceItemSyncService;
use App\Domains\Billing\Services\InvoiceService;
use App\Domains\Billing\Services\PaymentService;
use App\Domains\Billing\Services\ProjectInvoiceService;
use App\Http\Controllers\Controller;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class InvoiceController extends Controller
{
    public function __construct(
        private readonly InvoiceService $invoiceService,
        private readonly PaymentService $paymentService,
        private readonly InvoiceItemSyncService $invoiceItemSync,
        private readonly ProjectInvoiceService $projectInvoiceService,
    )
    {
        $this->middleware("indexProvider")->only("index");
    }

    /**
     * Display a listing of the resource.
     * @throws AuthorizationException
     */
    public function index(Request $request): Response
    {
        $this->authorize("viewAny", Invoice::class);
        $requestInputs = $request->only(['filters', 'sort', 'pageSize']);
        $invoices = $this->invoiceService->listInvoices($requestInputs);
        $canDelete = Gate::allows("delete", Invoice::class);
        $canEdit = Gate::allows("edit", new Invoice());
        return Inertia::render("Invoice/Index", compact("requestInputs", "invoices", "canEdit", "canDelete"));
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(StoreInvoiceRequest $request): \Illuminate\Http\RedirectResponse
    {

        $invoice = $this->invoiceService
            ->storeInvoice(new InvoiceDTO(
                $request->validated("owner_type"),
                $request->validated("owner_id"),
                auth()->id(),
                InvoiceStatus::WAITING_FOR_PAYMENT,
                $request->validated("discount") ?? 0
            ));
        InvoiceAcceptanceUpdateEvent::dispatch($request->validated("acceptance_id"), $invoice->id);
        return redirect()->back()->with([
            "success" => true,
            "status" => "Invoice created successfully.",
            "created_invoice_id" => $invoice->id,
        ]);

    }

    /**
     * Display the specified resource.
     * @throws AuthorizationException
     */
    public function show(Invoice $invoice): \Inertia\Response
    {
        $this->authorize("view", $invoice);
        $output=$this->invoiceService->loadForShow($invoice);
        return Inertia::render("Invoice/Print", [
            "invoice" => $invoice->isProjectOwned() ? $this->forProjectPrint($invoice, $output) : $output,
        ]);
    }


    /**
     * A project's invoice prints totals only: merged lines and a patient count, and nothing about
     * the patients themselves reaches the page.
     *
     * @param  array<string, mixed>  $output
     * @return array<string, mixed>
     */
    private function forProjectPrint(Invoice $invoice, array $output): array
    {
        $print = $this->projectInvoiceService->printData($invoice);

        return [
            ...Arr::except($output, ["acceptance", "acceptances", "invoice_items"]),
            "acceptance_items" => $print["lines"],
            "patients_count" => $print["patients_count"],
            "out_patient" => $print["out_patient"],
        ];
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(UpdateInvoiceRequest $request, Invoice $invoice): \Illuminate\Http\RedirectResponse
    {
        $data = $request->validated();
        $invoiceDto = InvoiceDTO::fromArray(array_merge($invoice->toArray(), $data));
        $this->invoiceService->updateInvoice($invoice, $invoiceDto);
        $this->invoiceItemSync->sync($invoice, $data["invoice_items"] ?? []);
        $this->paymentService->updatePayments($invoice, $data["payments"] ?? []);
        return redirect()->back()->with(["success" => true, "status" => "Invoice updated successfully."]);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Invoice $invoice): \Illuminate\Http\RedirectResponse
    {
        $this->authorize("delete", $invoice);
        $this->invoiceService->deleteInvoice($invoice);
        return redirect()->back()->with(["success" => true, "status" => "Invoice deleted successfully."]);
    }
}
