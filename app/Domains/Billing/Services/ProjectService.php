<?php

declare(strict_types=1);

namespace App\Domains\Billing\Services;

use App\Domains\Billing\Adapters\ReceptionAdapter;
use App\Domains\Billing\DTOs\ProjectDTO;
use App\Domains\Billing\Enums\ProjectStatus;
use App\Domains\Billing\Exceptions\ProjectException;
use App\Domains\Billing\Models\Invoice;
use App\Domains\Billing\Models\Project;
use App\Domains\Billing\Repositories\InvoiceRepository;
use App\Domains\Billing\Repositories\ProjectRepository;
use App\Domains\Reception\Enums\AcceptanceStatus;
use App\Domains\Reception\Models\Acceptance;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class ProjectService
{
    public function __construct(
        private readonly ProjectRepository $projectRepository,
        private readonly InvoiceRepository $invoiceRepository,
        private readonly ProjectInvoiceService $projectInvoiceService,
        private readonly InvoiceComposer $invoiceComposer,
        private readonly ReceptionAdapter $receptionAdapter,
    ) {}

    /**
     * @param  array<string, mixed>  $queryData
     * @return LengthAwarePaginator<int, Project>
     */
    public function listProjects(array $queryData): LengthAwarePaginator
    {
        return $this->projectRepository->listProjects($queryData);
    }

    /** @return EloquentCollection<int, Project> */
    public function listOpenForSelect(int $referrerId, ?string $search): EloquentCollection
    {
        return $this->projectRepository->listOpenForSelect($referrerId, $search);
    }

    public function createProject(ProjectDTO $dto, int $userId): Project
    {
        return $this->projectRepository->create([
            ...$dto->toArray(),
            'status' => ProjectStatus::OPEN,
            'created_by' => $userId,
        ]);
    }

    public function updateProject(Project $project, ProjectDTO $dto): Project
    {
        return DB::transaction(function () use ($project, $dto): Project {
            $project = $this->projectRepository->lock($project->id);

            // Its acceptances and invoices belong to the referrer it has now.
            if ($dto->referrerId !== $project->referrer_id && ! $this->isEmpty($project)) {
                throw new ProjectException('The referrer can only be changed while the project has no acceptances and no invoices.');
            }

            $oldName = $project->name;
            $project = $this->projectRepository->update($project, $dto->toArray());
            if ($project->name !== $oldName) {
                $this->projectInvoiceService->retitle($project, $oldName);
            }

            return $project;
        });
    }

    public function deleteProject(Project $project): void
    {
        DB::transaction(function () use ($project): void {
            $project = $this->projectRepository->lock($project->id);
            if (! $this->isEmpty($project)) {
                throw new ProjectException('Only a project without acceptances and invoices can be deleted. Cancel it instead.');
            }
            $this->projectRepository->delete($project);
        });
    }

    public function closeProject(Project $project): void
    {
        DB::transaction(function () use ($project): void {
            $project = $this->lockOpen($project->id);
            $left = $this->receptionAdapter->projectAcceptances($project->id)
                ->filter(fn (Acceptance $a) => ! $a->invoice_id && $a->status !== AcceptanceStatus::CANCELLED);
            if ($left->isNotEmpty()) {
                throw new ProjectException('These acceptances are not invoiced yet: '.$this->numbers($left).'.');
            }
            $this->projectRepository->update($project, ['status' => ProjectStatus::CLOSED]);
        });
    }

    public function reopenProject(Project $project): void
    {
        DB::transaction(function () use ($project): void {
            $project = $this->projectRepository->lock($project->id);
            if ($project->status !== ProjectStatus::CLOSED) {
                throw new ProjectException('Only a closed project can be reopened.');
            }
            $this->projectRepository->update($project, ['status' => ProjectStatus::OPEN]);
        });
    }

    /** Give up on the project: its acceptances carry on as ordinary ones, back on their TAT. */
    public function cancelProject(Project $project): void
    {
        DB::transaction(function () use ($project): void {
            $project = $this->projectRepository->lock($project->id);
            if ($project->status === ProjectStatus::CANCELLED) {
                throw new ProjectException('This project is already cancelled.');
            }
            if ($this->projectRepository->hasInvoices($project, activeOnly: true)) {
                throw new ProjectException('Cancel the invoices of this project first.');
            }
            $this->receptionAdapter->releaseAllFromProject($project->id);
            $this->projectRepository->update($project, ['status' => ProjectStatus::CANCELLED]);
        });
    }

    /**
     * Put acceptances into the project, all or none.
     *
     * @param  list<int>  $acceptanceIds
     */
    public function addAcceptances(Project $project, array $acceptanceIds): void
    {
        DB::transaction(function () use ($project, $acceptanceIds): void {
            $project = $this->lockOpen($project->id);
            $acceptances = $this->receptionAdapter->lockAcceptances($acceptanceIds);

            $this->refuse($acceptances, fn (Acceptance $a) => $a->referrer_id !== $project->referrer_id, 'belong to another referrer');
            $this->refuse($acceptances, fn (Acceptance $a) => $a->project_id !== null && $a->project_id !== $project->id, 'are already in another project');
            $this->refuse($acceptances, fn (Acceptance $a) => $a->invoice_id !== null && $a->project_id === null, 'already have an invoice');
            $this->refuse($acceptances, fn (Acceptance $a) => $a->status === AcceptanceStatus::CANCELLED, 'are cancelled');

            $this->receptionAdapter->setProject($acceptances, $project->id);
        });
    }

    /** Take one acceptance out of the project, off its invoice first if it is on one. */
    public function removeAcceptance(Project $project, Acceptance $acceptance): void
    {
        DB::transaction(function () use ($project, $acceptance): void {
            $project = $this->lockOpen($project->id);
            $acceptance = $this->lockOne($acceptance->id);
            if ($acceptance->project_id !== $project->id) {
                throw new ProjectException("Acceptance #{$acceptance->id} is not in this project.");
            }

            $this->takeOffInvoice($acceptance);
            $this->receptionAdapter->setProject(collect([$acceptance]), null);
        });
    }

    /**
     * The project chosen on the acceptance itself: put it there, move it, or take it out.
     */
    public function changeAcceptanceProject(Acceptance $acceptance, ?int $projectId): void
    {
        if ($acceptance->project_id === $projectId) {
            return;
        }

        DB::transaction(function () use ($acceptance, $projectId): void {
            $current = $acceptance->project_id ? $this->projectRepository->find($acceptance->project_id) : null;
            if ($current) {
                $this->removeAcceptance($current, $acceptance);
            }
            $target = $projectId ? $this->projectRepository->find($projectId) : null;
            if ($target) {
                $this->addAcceptances($target, [$acceptance->id]);
            }
        });
        $acceptance->refresh();
    }

    /**
     * Bill the chosen acceptances on one new invoice. The project is held while this runs and every
     * acceptance is read again, so nothing can be billed twice.
     *
     * @param  list<int>  $acceptanceIds
     */
    public function generateInvoice(Project $project, array $acceptanceIds, int $userId): Invoice
    {
        return DB::transaction(function () use ($project, $acceptanceIds, $userId): Invoice {
            $project = $this->lockOpen($project->id);

            return $this->projectInvoiceService->create($project, $this->billable($project, $acceptanceIds), $userId);
        });
    }

    /** @param  list<int>  $acceptanceIds */
    public function addToInvoice(Project $project, Invoice $invoice, array $acceptanceIds): void
    {
        DB::transaction(function () use ($project, $invoice, $acceptanceIds): void {
            $project = $this->lockOpen($project->id);
            $invoice = $this->editableInvoice($project, $invoice);
            $this->projectInvoiceService->attach($invoice, $this->billable($project, $acceptanceIds));
        });
    }

    /** Take one acceptance off its invoice; it stays in the project, not invoiced. */
    public function removeFromInvoice(Project $project, Invoice $invoice, Acceptance $acceptance): void
    {
        DB::transaction(function () use ($project, $invoice, $acceptance): void {
            $project = $this->lockOpen($project->id);
            $invoice = $this->editableInvoice($project, $invoice);
            $acceptance = $this->lockOne($acceptance->id);
            if ($acceptance->invoice_id !== $invoice->id) {
                throw new ProjectException("Acceptance #{$acceptance->id} is not on this invoice.");
            }
            $this->takeOffInvoice($acceptance);
        });
    }

    /**
     * Everything the project page shows.
     *
     * @return array{acceptances: list<array<string, mixed>>, invoices: list<array<string, mixed>>}
     */
    public function loadForShow(Project $project, bool $withMoney): array
    {
        $invoices = $this->invoiceRepository->listProjectInvoices($project->id);
        $numbers = $invoices->pluck('invoiceNo', 'id');
        $locked = $invoices->mapWithKeys(fn (Invoice $i) => [$i->id => $this->invoiceComposer->isLocked($i)]);

        $acceptances = $this->receptionAdapter->projectAcceptances($project->id, forDisplay: true);

        return [
            'acceptances' => array_values($acceptances->map(fn (Acceptance $a) => [
                'id' => $a->id,
                'patient_name' => $a->patient?->fullName,
                'patient_id_no' => $a->patient?->idNo,
                'reference_code' => $a->referenceCode,
                'status' => $a->status->value,
                'created_at' => $a->created_at,
                'tests' => $a->acceptanceItems->map(fn ($item) => $item->test?->name)->filter()->unique()->values(),
                'amount' => $withMoney
                    ? round((float) $a->acceptanceItems->sum('price') - (float) $a->acceptanceItems->sum('discount'), 3)
                    : null,
                'invoice_id' => $a->invoice_id,
                'invoice_no' => $numbers[$a->invoice_id] ?? null,
                'invoice_locked' => (bool) ($locked[$a->invoice_id] ?? false),
            ])->all()),
            'invoices' => array_values($invoices->map(fn (Invoice $i) => [
                'id' => $i->id,
                'invoice_no' => $i->invoiceNo,
                'status' => $i->status,
                'created_at' => $i->created_at,
                'acceptances_count' => $acceptances->where('invoice_id', $i->id)->count(),
                'locked' => $locked[$i->id],
                'total' => $withMoney
                    ? round((float) $i->invoice_items_sum_price - (float) $i->invoice_items_sum_discount, 3)
                    : null,
                'paid' => $withMoney ? round((float) $i->payments_sum_price, 3) : null,
            ])->all()),
        ];
    }

    /**
     * Acceptances that could join the project now.
     *
     * @return LengthAwarePaginator<int, Acceptance>
     */
    public function availableAcceptances(Project $project, ?string $search, int $perPage = 50): LengthAwarePaginator
    {
        return $this->receptionAdapter->acceptancesWithoutProject($project->referrer_id, $search, $perPage);
    }

    /**
     * @param  list<int>  $acceptanceIds
     * @return Collection<int, Acceptance>
     */
    private function billable(Project $project, array $acceptanceIds): Collection
    {
        $acceptances = $this->receptionAdapter->lockAcceptances($acceptanceIds);

        $this->refuse($acceptances, fn (Acceptance $a) => $a->project_id !== $project->id, 'are not in this project');
        $this->refuse($acceptances, fn (Acceptance $a) => $a->invoice_id !== null, 'are already on an invoice');
        $this->refuse($acceptances, fn (Acceptance $a) => $a->status === AcceptanceStatus::CANCELLED, 'are cancelled');
        // Attaching an invoice finalizes a pending acceptance, so one still being registered
        // would be pushed on to sampling half filled in.
        $this->refuse($acceptances, fn (Acceptance $a) => $a->status === AcceptanceStatus::PENDING, 'are still being registered');

        return $acceptances;
    }

    /**
     * @param  Collection<int, Acceptance>  $acceptances
     * @param  callable(Acceptance): bool  $isWrong
     */
    private function refuse(Collection $acceptances, callable $isWrong, string $because): void
    {
        $wrong = $acceptances->filter($isWrong);
        if ($wrong->isNotEmpty()) {
            throw new ProjectException("These acceptances {$because}: ".$this->numbers($wrong).'.');
        }
    }

    /** @param  Collection<int, Acceptance>  $acceptances */
    private function numbers(Collection $acceptances): string
    {
        return $acceptances->map(fn (Acceptance $a) => "#{$a->id}")->join(', ');
    }

    private function takeOffInvoice(Acceptance $acceptance): void
    {
        $this->projectInvoiceService->assertCanLeave($acceptance);
        $invoice = $acceptance->invoice_id ? $this->invoiceRepository->findInvoiceById($acceptance->invoice_id) : null;
        if ($invoice) {
            $this->projectInvoiceService->detach($invoice, $acceptance->id);
            $acceptance->refresh();
        }
    }

    private function editableInvoice(Project $project, Invoice $invoice): Invoice
    {
        $invoice->refresh();
        if (! $invoice->isProjectOwned() || $invoice->owner_id !== $project->id) {
            throw new ProjectException('This invoice does not belong to this project.');
        }
        if ($this->invoiceComposer->isLocked($invoice)) {
            throw new ProjectException('This invoice is paid, cancelled or on a statement, so it can no longer be changed.');
        }

        return $invoice;
    }

    private function lockOne(int $acceptanceId): Acceptance
    {
        return $this->receptionAdapter->lockAcceptances([$acceptanceId])->firstOrFail();
    }

    private function lockOpen(int $projectId): Project
    {
        $project = $this->projectRepository->lock($projectId);
        if (! $project->isOpen()) {
            throw new ProjectException("Project \"{$project->name}\" is {$project->status->value}, so it can no longer be changed.");
        }

        return $project;
    }

    private function isEmpty(Project $project): bool
    {
        return ! $this->receptionAdapter->projectHasAcceptances($project->id)
            && ! $this->projectRepository->hasInvoices($project);
    }
}
