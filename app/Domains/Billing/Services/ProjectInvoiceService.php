<?php

declare(strict_types=1);

namespace App\Domains\Billing\Services;

use App\Domains\Billing\Adapters\ReceptionAdapter;
use App\Domains\Billing\DTOs\InvoiceDTO;
use App\Domains\Billing\Enums\InvoiceItemKind;
use App\Domains\Billing\Enums\InvoiceStatus;
use App\Domains\Billing\Events\InvoiceAcceptanceUpdateEvent;
use App\Domains\Billing\Exceptions\ProjectException;
use App\Domains\Billing\Models\Invoice;
use App\Domains\Billing\Models\InvoiceItem;
use App\Domains\Billing\Models\Project;
use App\Domains\Billing\Repositories\InvoiceRepository;
use App\Domains\Reception\Models\Acceptance;
use Illuminate\Support\Collection;

/**
 * Invoices owned by a project. Unlike every other invoice they cover several acceptances, so one
 * acceptance coming or going changes the invoice instead of replacing or cancelling it.
 */
class ProjectInvoiceService
{
    public function __construct(
        private readonly InvoiceService $invoiceService,
        private readonly InvoiceRepository $invoiceRepository,
        private readonly InvoiceComposer $invoiceComposer,
        private readonly ReceptionAdapter $receptionAdapter,
    ) {}

    /** @param  Collection<int, Acceptance>  $acceptances */
    public function create(Project $project, Collection $acceptances, int $userId): Invoice
    {
        $invoice = $this->invoiceService->storeInvoice(new InvoiceDTO(
            'project',
            $project->id,
            $userId,
            InvoiceStatus::WAITING_FOR_PAYMENT,
            0,
            ['title' => $project->name, 'lines' => []],
        ));
        $this->attach($invoice, $acceptances);

        return $invoice;
    }

    /**
     * Put acceptances on the invoice, then build its lines once for all of them.
     *
     * @param  Collection<int, Acceptance>  $acceptances
     */
    public function attach(Invoice $invoice, Collection $acceptances): void
    {
        foreach ($acceptances as $acceptance) {
            InvoiceAcceptanceUpdateEvent::dispatch($acceptance->id, $invoice->id, false);
        }
        $this->invoiceComposer->recompose($invoice->unsetRelation('acceptances'));
        $this->refreshStatus($invoice);
    }

    /**
     * Why this acceptance may not be taken off its project invoice now, or null when it may (or
     * when it is not on one).
     */
    public function reasonItCannotLeave(Acceptance $acceptance): ?string
    {
        $invoice = $acceptance->invoice_id ? $this->invoiceRepository->findInvoiceById($acceptance->invoice_id) : null;
        if (! $invoice?->isProjectOwned()) {
            return null;
        }

        $number = $this->invoiceRepository->getInvoiceNo($invoice);
        if ($this->invoiceComposer->isLocked($invoice)) {
            return "Acceptance #{$acceptance->id} is on project invoice {$number}, which is already paid or on a statement.";
        }

        // The invoice would be left with less to pay than has already been paid.
        $left = $invoice->totalAmount() - $this->amountOf($invoice, $acceptance->id);
        if ((float) $invoice->payments()->sum('price') > round($left, 3)) {
            return "Project invoice {$number} has payments that would be more than its total without acceptance #{$acceptance->id}.";
        }

        return null;
    }

    /** @throws ProjectException */
    public function assertCanLeave(Acceptance $acceptance): void
    {
        $reason = $this->reasonItCannotLeave($acceptance);
        if ($reason !== null) {
            throw new ProjectException($reason);
        }
    }

    /**
     * Take one acceptance, with all its lines, off the invoice. The others keep theirs; when it was
     * the last one, there is nothing left to bill and the invoice is cancelled.
     */
    public function detach(Invoice $invoice, int $acceptanceId): void
    {
        if (! $this->receptionAdapter->invoiceHasOtherActiveAcceptances($invoice->id, $acceptanceId)) {
            $this->invoiceService->cancelInvoice($invoice);

            return;
        }

        $this->receptionAdapter->releaseFromInvoice($invoice->id, $acceptanceId);
        $this->invoiceRepository->removeAcceptanceItems($invoice, $acceptanceId);
        $this->invoiceComposer->recompose($invoice->unsetRelation('acceptances'));
        $this->refreshStatus($invoice);
    }

    /** Give the project's new name to the invoices that can still change and still carry the old one. */
    public function retitle(Project $project, string $oldName): void
    {
        foreach ($project->invoices()->with('statement')->get() as $invoice) {
            $subject = $invoice->subject ?? [];
            if (! $this->invoiceComposer->isLocked($invoice) && ($subject['title'] ?? null) === $oldName) {
                $this->invoiceRepository->updateInvoice($invoice, ['subject' => [...$subject, 'title' => $project->name]]);
            }
        }
    }

    /**
     * The lines as they are printed: the same test at the same rate is one line for all patients,
     * with Qty saying how many times it was ordered. The stored lines stay one set per acceptance.
     *
     * @return array{lines: list<array<string, mixed>>, patients_count: int, out_patient: bool}
     */
    public function printData(Invoice $invoice): array
    {
        $items = $invoice->invoiceItems()->with(['test', 'acceptanceItems:id,invoice_item_id,panel_id'])->orderBy('id')->get();

        $lines = [];
        foreach ($items as $item) {
            $qty = $this->orderedQty($item);
            $rate = round((float) $item->price / $qty, 3);
            $merges = $item->test_id !== null && in_array($item->kind, [InvoiceItemKind::TEST, InvoiceItemKind::PANEL], true);
            $key = $merges
                ? implode('|', [$item->kind->value, $item->test_id, number_format($rate, 3, '.', ''), $item->title])
                : "item|{$item->id}";

            if (! isset($lines[$key])) {
                $lines[$key] = [
                    'id' => $item->id,
                    'code' => $item->code ?: $item->test?->code,
                    'title' => $item->title,
                    'description' => $item->description,
                    'qty' => 0,
                    'unit_price' => $rate,
                    'price' => 0.0,
                    'discount' => 0.0,
                ];
            } elseif ($lines[$key]['description'] !== $item->description) {
                // Details that differ between patients cannot describe the merged line.
                $lines[$key]['description'] = null;
            }

            $lines[$key]['qty'] += $qty;
            $lines[$key]['price'] = round($lines[$key]['price'] + (float) $item->price, 3);
            $lines[$key]['discount'] = round($lines[$key]['discount'] + (float) $item->discount, 3);
        }

        // From the lines rather than the invoice's acceptances: a cancelled invoice has let those
        // go, but still prints as it was.
        $acceptances = $this->receptionAdapter->acceptancesForPrint(
            array_values($items->pluck('acceptance_id')->filter()->unique()->map(fn ($id) => (int) $id)->all())
        );

        return [
            'lines' => array_values($lines),
            'patients_count' => $acceptances->unique('patient_id')->count(),
            'out_patient' => $acceptances->isNotEmpty() && $acceptances->every(fn (Acceptance $a) => $a->out_patient),
        ];
    }

    /**
     * How many orders a stored line stands for. A "combine on invoice" line is kept with Qty 1
     * however many orders it adds up, so those are counted; a line finance edited keeps its Qty.
     */
    private function orderedQty(InvoiceItem $item): int
    {
        if ($item->isLocked() || empty($item->customParameters['combined'])) {
            return max(1, $item->qty);
        }

        $orders = $item->kind === InvoiceItemKind::PANEL
            ? $item->acceptanceItems->unique('panel_id')->count()
            : $item->acceptanceItems->count();

        return max(1, $orders);
    }

    private function amountOf(Invoice $invoice, int $acceptanceId): float
    {
        return (float) $invoice->invoiceItems()
            ->where('acceptance_id', $acceptanceId)
            ->get()
            ->sum(fn (InvoiceItem $item) => (float) $item->price - (float) $item->discount);
    }

    /** The total moved, so a part-paid invoice may now be fully paid (or the other way round). */
    private function refreshStatus(Invoice $invoice): void
    {
        if ($invoice->payments()->exists()) {
            $this->invoiceService->updateStatus($invoice);
        }
    }
}
