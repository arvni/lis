<?php

declare(strict_types=1);

namespace Tests\Feature\Billing;

use App\Domains\Billing\Enums\InvoiceItemKind;
use App\Domains\Billing\Enums\InvoiceStatus;
use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Enums\ProjectStatus;
use App\Domains\Billing\Exceptions\ProjectException;
use App\Domains\Billing\Exports\InvoicesExport;
use App\Domains\Billing\Models\Invoice;
use App\Domains\Billing\Models\Payment;
use App\Domains\Billing\Models\Project;
use App\Domains\Billing\Models\Statement;
use App\Domains\Billing\Services\BillingDashboardService;
use App\Domains\Billing\Services\DailyCashReportService;
use App\Domains\Billing\Services\InvoiceItemSyncService;
use App\Domains\Billing\Services\InvoiceService;
use App\Domains\Billing\Services\ProjectInvoiceService;
use App\Domains\Billing\Services\ProjectService;
use App\Domains\Billing\Services\StatementService;
use App\Domains\Laboratory\Enums\TestType;
use App\Domains\Laboratory\Models\Method;
use App\Domains\Laboratory\Models\MethodTest;
use App\Domains\Laboratory\Models\Test;
use App\Domains\Reception\Enums\AcceptanceStatus;
use App\Domains\Reception\Models\Acceptance;
use App\Domains\Reception\Models\AcceptanceItem;
use App\Domains\Reception\Models\Patient;
use App\Domains\Reception\Repositories\AcceptanceItemRepository;
use App\Domains\Reception\Services\AcceptanceService;
use App\Domains\Reception\Services\TATService;
use App\Domains\Referrer\Models\Referrer;
use App\Domains\Referrer\Services\ReferrerService;
use App\Domains\User\Models\User;
use App\Http\Resources\StatementResource;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class ProjectTest extends TestCase
{
    use RefreshDatabase;

    private ProjectService $projects;

    private User $user;

    private Referrer $referrer;

    private Project $project;

    private MethodTest $vitaminD;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->user = User::factory()->create();
        $this->actingAs($this->user);
        $this->projects = app(ProjectService::class);
        $this->referrer = $this->makeReferrer('Clinic A');
        $this->project = $this->makeProject('Staff Screening', $this->referrer);
        $this->vitaminD = $this->makeTest('Vitamin D');
    }

    // ── Invoices ─────────────────────────────────────────────────────────────

    public function test_one_project_gets_several_invoices_each_with_the_acceptances_finance_picked(): void
    {
        [$a, $b, $c] = $this->acceptances(3);

        $first = $this->projects->generateInvoice($this->project, [$a->id, $b->id], $this->user->id);
        $second = $this->projects->generateInvoice($this->project, [$c->id], $this->user->id);

        $this->assertSame('project', $first->owner_type);
        $this->assertSame($this->project->id, $first->owner_id);
        $this->assertSame('Staff Screening', $first->subject['title']);
        $this->assertSame([$first->id, $first->id, $second->id], [$a->fresh()->invoice_id, $b->fresh()->invoice_id, $c->fresh()->invoice_id]);
        $this->assertEqualsWithDelta(200.0, $first->totalAmount(), 0.001);
        $this->assertEqualsWithDelta(100.0, $second->totalAmount(), 0.001);
    }

    public function test_an_acceptance_is_never_billed_twice(): void
    {
        [$a, $b] = $this->acceptances(2);
        $this->projects->generateInvoice($this->project, [$a->id], $this->user->id);

        $this->assertRefused("#{$a->id}", fn () => $this->projects->generateInvoice($this->project, [$a->id, $b->id], $this->user->id));

        $this->assertNull($b->fresh()->invoice_id);
        $this->assertSame(1, Invoice::count());
    }

    public function test_pending_cancelled_and_foreign_acceptances_cannot_be_invoiced(): void
    {
        $pending = $this->makeAcceptance(status: AcceptanceStatus::PENDING);
        $cancelled = $this->makeAcceptance(status: AcceptanceStatus::CANCELLED);
        $foreign = $this->makeAcceptance(project: null);

        foreach ([$pending, $cancelled, $foreign] as $acceptance) {
            $this->assertRefused("#{$acceptance->id}", fn () => $this->projects->generateInvoice($this->project, [$acceptance->id], $this->user->id));
        }
        $this->assertSame(0, Invoice::count());
        $this->assertSame(AcceptanceStatus::PENDING, $pending->fresh()->status);
    }

    public function test_acceptances_can_join_and_leave_an_unlocked_invoice(): void
    {
        [$a, $b, $c] = $this->acceptances(3);
        $invoice = $this->projects->generateInvoice($this->project, [$a->id, $b->id], $this->user->id);

        $this->projects->addToInvoice($this->project, $invoice, [$c->id]);
        $this->assertEqualsWithDelta(300.0, $invoice->totalAmount(), 0.001);

        // A line finance edited is locked; it must still go with its acceptance.
        $line = $invoice->invoiceItems()->where('acceptance_id', $a->id)->firstOrFail();
        app(InvoiceItemSyncService::class)->sync($invoice, [['id' => $line->id, 'title' => 'Edited', 'unit_price' => 80, 'qty' => 1]]);
        $this->projects->removeFromInvoice($this->project, $invoice, $a);

        $this->assertNull($a->fresh()->invoice_id);
        $this->assertSame($this->project->id, $a->fresh()->project_id);
        $this->assertEqualsWithDelta(200.0, $invoice->totalAmount(), 0.001);

        // And it can come back with its normal price.
        $this->projects->addToInvoice($this->project, $invoice, [$a->id]);
        $this->assertEqualsWithDelta(300.0, $invoice->totalAmount(), 0.001);
    }

    public function test_a_paid_invoice_is_locked_but_the_project_can_still_be_billed(): void
    {
        [$a, $b] = $this->acceptances(2);
        $invoice = $this->projects->generateInvoice($this->project, [$a->id], $this->user->id);
        $this->pay($invoice, 100);
        app(InvoiceService::class)->updateStatus($invoice);

        $this->assertRefused('paid', fn () => $this->projects->addToInvoice($this->project, $invoice, [$b->id]));
        $this->assertRefused('paid', fn () => $this->projects->removeFromInvoice($this->project, $invoice, $a));
        $this->assertRefused('paid', fn () => $this->projects->removeAcceptance($this->project, $a));

        $this->projects->generateInvoice($this->project, [$b->id], $this->user->id);
        $this->assertSame(2, Invoice::count());
    }

    public function test_removal_is_refused_when_payments_would_exceed_the_total(): void
    {
        [$a, $b] = $this->acceptances(2);
        $invoice = $this->projects->generateInvoice($this->project, [$a->id, $b->id], $this->user->id);
        $this->pay($invoice, 150);
        app(InvoiceService::class)->updateStatus($invoice);

        $this->assertRefused('payments', fn () => $this->projects->removeFromInvoice($this->project, $invoice, $a));
        $this->assertSame($invoice->id, $a->fresh()->invoice_id);
    }

    public function test_cancelling_an_invoice_returns_its_acceptances_to_be_invoiced_again(): void
    {
        [$a, $b] = $this->acceptances(2);
        $invoice = $this->projects->generateInvoice($this->project, [$a->id, $b->id], $this->user->id);

        app(InvoiceService::class)->cancelInvoice($invoice);

        $this->assertNull($a->fresh()->invoice_id);
        $this->assertSame(2, $invoice->invoiceItems()->count(), 'the cancelled invoice keeps its lines');

        $again = $this->projects->generateInvoice($this->project, [$a->id, $b->id], $this->user->id);
        $this->assertEqualsWithDelta(200.0, $again->totalAmount(), 0.001);

        app(InvoiceService::class)->updateStatus($invoice);
        $this->assertSame(InvoiceStatus::CANCELED->value, $invoice->fresh()->status);
    }

    // ── One acceptance cancelled, deleted, restored ──────────────────────────

    public function test_cancelling_one_acceptance_leaves_the_others_invoice_alone(): void
    {
        [$a, $b] = $this->acceptances(2);
        $invoice = $this->projects->generateInvoice($this->project, [$a->id, $b->id], $this->user->id);

        app(AcceptanceService::class)->cancelAcceptance($a->fresh());

        $this->assertSame(InvoiceStatus::WAITING_FOR_PAYMENT->value, $invoice->fresh()->status);
        $this->assertEqualsWithDelta(100.0, $invoice->totalAmount(), 0.001);
        $this->assertNull($a->fresh()->invoice_id);
        $this->assertSame($invoice->id, $b->fresh()->invoice_id);

        // Nothing is left to bill once the last one goes.
        app(AcceptanceService::class)->cancelAcceptance($b->fresh());
        $this->assertSame(InvoiceStatus::CANCELED->value, $invoice->fresh()->status);
    }

    public function test_a_deleted_acceptance_comes_back_to_the_project_not_invoiced(): void
    {
        [$a, $b] = $this->acceptances(2);
        $invoice = $this->projects->generateInvoice($this->project, [$a->id, $b->id], $this->user->id);

        app(AcceptanceService::class)->deleteAcceptance($a->fresh());
        $this->assertEqualsWithDelta(100.0, $invoice->totalAmount(), 0.001);

        app(AcceptanceService::class)->restoreAcceptance(Acceptance::withTrashed()->findOrFail($a->id));
        $this->assertNull($a->fresh()->invoice_id);
        $this->assertSame($this->project->id, $a->fresh()->project_id);
        $this->assertEqualsWithDelta(100.0, $invoice->totalAmount(), 0.001);
    }

    public function test_an_acceptance_on_a_paid_project_invoice_cannot_be_cancelled_or_deleted(): void
    {
        [$a, $b] = $this->acceptances(2);
        $invoice = $this->projects->generateInvoice($this->project, [$a->id, $b->id], $this->user->id);
        $this->pay($invoice, 200);
        app(InvoiceService::class)->updateStatus($invoice);

        $this->assertRefused('paid', fn () => app(AcceptanceService::class)->cancelAcceptance($a->fresh()));
        $this->assertRefused('paid', fn () => app(AcceptanceService::class)->deleteAcceptance($a->fresh()));
        $this->assertSame(AcceptanceStatus::PROCESSING, $a->fresh()->status);
    }

    // ── Membership and life cycle ────────────────────────────────────────────

    public function test_only_free_acceptances_of_the_same_referrer_can_join(): void
    {
        $other = $this->makeReferrer('Clinic B');
        $foreign = $this->makeAcceptance(project: null, referrer: $other);
        $cancelled = $this->makeAcceptance(project: null, status: AcceptanceStatus::CANCELLED);
        $taken = $this->makeAcceptance(project: $this->makeProject('Second', $this->referrer));
        $invoiced = $this->makeAcceptance(project: null);
        $invoiced->update(['invoice_id' => $this->plainInvoice($invoiced)->id]);
        $free = $this->makeAcceptance(project: null);

        foreach ([$foreign, $cancelled, $taken, $invoiced] as $acceptance) {
            $this->assertRefused("#{$acceptance->id}", fn () => $this->projects->addAcceptances($this->project, [$free->id, $acceptance->id]));
        }
        $this->assertNull($free->fresh()->project_id, 'all or none');

        $available = $this->projects->availableAcceptances($this->project, null);
        $this->assertSame([$free->id], collect($available->items())->pluck('id')->all());

        $this->projects->addAcceptances($this->project, [$free->id]);
        $this->assertSame($this->project->id, $free->fresh()->project_id);
    }

    public function test_a_project_closes_only_when_everything_is_invoiced(): void
    {
        [$a, $b] = $this->acceptances(2);
        $this->makeAcceptance(status: AcceptanceStatus::CANCELLED);
        $this->projects->generateInvoice($this->project, [$a->id], $this->user->id);

        $this->assertRefused("#{$b->id}", fn () => $this->projects->closeProject($this->project));

        $this->projects->generateInvoice($this->project, [$b->id], $this->user->id);
        $this->projects->closeProject($this->project);
        $this->assertSame(ProjectStatus::CLOSED, $this->project->fresh()->status);
        $this->assertRefused('closed', fn () => $this->projects->addAcceptances($this->project, [$this->makeAcceptance(project: null)->id]));

        $this->projects->reopenProject($this->project);
        $this->assertTrue($this->project->fresh()->isOpen());
    }

    public function test_cancelling_a_project_needs_its_invoices_cancelled_and_frees_the_acceptances(): void
    {
        [$a] = $this->acceptances(1);
        $invoice = $this->projects->generateInvoice($this->project, [$a->id], $this->user->id);
        $this->assertRefused('invoices', fn () => $this->projects->cancelProject($this->project));

        app(InvoiceService::class)->cancelInvoice($invoice);
        $this->projects->cancelProject($this->project);

        $this->assertNull($a->fresh()->project_id);
        $this->assertSame(ProjectStatus::CANCELLED, $this->project->fresh()->status);
        $this->assertRefused('deleted', fn () => $this->projects->deleteProject($this->project));
    }

    public function test_renaming_changes_only_invoices_that_can_still_change(): void
    {
        [$a, $b] = $this->acceptances(2);
        $paid = $this->projects->generateInvoice($this->project, [$a->id], $this->user->id);
        $this->pay($paid, 100);
        app(InvoiceService::class)->updateStatus($paid);
        $open = $this->projects->generateInvoice($this->project, [$b->id], $this->user->id);
        $this->grant('Billing.Projects.Edit Project');

        $this->put(route('projects.update', $this->project), ['name' => 'New Name', 'referrer_id' => $this->referrer->id])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('New Name', $open->fresh()->subject['title']);
        $this->assertSame('Staff Screening', $paid->fresh()->subject['title']);

        $this->put(route('projects.update', $this->project), ['name' => 'New Name', 'referrer_id' => $this->makeReferrer('Clinic B')->id])
            ->assertSessionHasErrors('message');
        $this->assertSame($this->referrer->id, $this->project->fresh()->referrer_id);
    }

    public function test_the_project_is_chosen_on_the_acceptance_and_keeps_the_referrer(): void
    {
        $other = $this->makeReferrer('Clinic B');
        $acceptance = $this->makeAcceptance(project: null, status: AcceptanceStatus::PENDING);
        $service = app(AcceptanceService::class);

        $service->updateAcceptance($acceptance, ['step' => 2, 'referrer' => ['id' => $this->referrer->id], 'project' => ['id' => $this->project->id]]);
        $this->assertSame($this->project->id, $acceptance->fresh()->project_id);

        // A request that doesn't mention the project leaves it alone, but can't change the referrer.
        $service->updateAcceptance($acceptance->fresh(), ['step' => 2, 'referrer' => ['id' => $this->referrer->id]]);
        $this->assertSame($this->project->id, $acceptance->fresh()->project_id);
        try {
            $service->updateAcceptance($acceptance->fresh(), ['step' => 2, 'referrer' => ['id' => $other->id]]);
            $this->fail('The referrer changed inside a project.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('project', $e->getMessage());
        }

        $theirs = $this->makeProject('Theirs', $other);
        $service->updateAcceptance($acceptance->fresh(), ['step' => 2, 'referrer' => ['id' => $other->id], 'project' => ['id' => $theirs->id]]);
        $this->assertSame([$other->id, $theirs->id], [$acceptance->fresh()->referrer_id, $acceptance->fresh()->project_id]);

        $service->updateAcceptance($acceptance->fresh(), ['step' => 2, 'referrer' => ['id' => $other->id], 'project' => null]);
        $this->assertNull($acceptance->fresh()->project_id);
    }

    // ── Print ────────────────────────────────────────────────────────────────

    public function test_print_merges_the_same_test_and_names_no_patient(): void
    {
        $panel = $this->makeTest('Fertility Panel', TestType::PANEL);
        $acceptances = $this->acceptances(3);
        foreach ($acceptances as $acceptance) {
            $panelId = (string) Str::uuid();
            $this->addItem($acceptance, $panel, 20, 2, $panelId);
            $this->addItem($acceptance, $panel, 30, 3, $panelId);
        }
        // Same test at another price stays on its own line.
        $this->addItem($acceptances[0], $this->vitaminD, 70);

        $invoice = $this->projects->generateInvoice($this->project, array_map(fn ($a) => $a->id, $acceptances), $this->user->id);
        app(InvoiceItemSyncService::class)->sync($invoice, [['title' => 'Courier', 'unit_price' => 5, 'qty' => 1, 'kind' => InvoiceItemKind::MANUAL_FEE->value]]);

        $print = app(ProjectInvoiceService::class)->printData($invoice);
        $lines = collect($print['lines'])->map(fn ($l) => [$l['title'], $l['qty'], $l['unit_price'], $l['price'], $l['discount']])->all();
        $this->assertEqualsCanonicalizing([
            ['Vitamin D', 3, 100.0, 300.0, 0.0],
            ['Vitamin D', 1, 70.0, 70.0, 0.0],
            ['Fertility Panel', 3, 50.0, 150.0, 15.0],
            ['Courier', 1, 5.0, 5.0, 0.0],
        ], $lines);
        $this->assertSame(3, $print['patients_count']);
        $this->assertEqualsWithDelta($invoice->totalAmount(), collect($print['lines'])->sum(fn ($l) => $l['price'] - $l['discount']), 0.001);

        $this->grant('Billing.Invoices.View Invoice');
        $response = $this->get(route('invoices.show', $invoice))->assertOk();
        $response->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Invoice/Print')
            ->where('invoice.owner.name', 'Staff Screening')
            ->where('invoice.owner.billingInfo.name', 'Clinic A Billing')
            ->where('invoice.patients_count', 3)
            ->missing('invoice.acceptance'));
        $this->assertStringNotContainsString('Patient ', $response->getContent());
    }

    public function test_print_counts_the_orders_behind_a_combined_line(): void
    {
        $embryo = $this->makeTest('PGT', extra: ['parameters' => [['id' => 'p', 'value' => 'n']], 'formula' => '10*n', 'combine_on_invoice' => true]);
        $a = $this->makeAcceptance(method: null);
        $this->addItem($a, $embryo, 50);
        $this->addItem($a, $embryo, 50);
        $b = $this->makeAcceptance(method: null);
        $this->addItem($b, $embryo, 50);

        $invoice = $this->projects->generateInvoice($this->project, [$a->id, $b->id], $this->user->id);

        $this->assertSame(2, $invoice->invoiceItems()->count());
        $lines = app(ProjectInvoiceService::class)->printData($invoice)['lines'];
        $this->assertCount(1, $lines);
        $this->assertSame([3, 50.0, 150.0], [$lines[0]['qty'], $lines[0]['unit_price'], $lines[0]['price']]);
    }

    // ── TAT ──────────────────────────────────────────────────────────────────

    public function test_project_acceptances_are_outside_tat_until_they_leave(): void
    {
        $inProject = $this->makeAcceptance();
        $ordinary = $this->makeAcceptance(project: null);
        $tat = app(TATService::class);
        $alerts = fn () => app(AcceptanceItemRepository::class)->getOpenItemsForTests([$this->vitaminD->test_id])->pluck('acceptance_id')->all();

        $this->assertSame([$ordinary->id], $tat->getItems()->pluck('id')->all());
        $this->assertSame([$ordinary->id], $alerts());

        $query = ['filters' => [], 'sort' => ['field' => 'id', 'sort' => 'asc']];
        $dates = fn () => collect(app(AcceptanceService::class)->listAcceptances($query)->items())->pluck('report_date', 'id');
        $this->assertNull($dates()[$inProject->id]);
        $this->assertNotNull($dates()[$ordinary->id]);
        $this->assertNull($inProject->fresh()->reportDate->report_date);
        $this->assertNotNull($ordinary->fresh()->reportDate->report_date);

        $this->projects->removeAcceptance($this->project, $inProject);
        $this->assertCount(2, $tat->getItems());
        $this->assertNotNull($dates()[$inProject->id]);
        $this->assertNotNull($inProject->fresh()->reportDate->report_date);
    }

    // ── Reports that read invoices ───────────────────────────────────────────

    public function test_money_on_a_shared_invoice_is_counted_once(): void
    {
        $acceptances = $this->acceptances(3);
        $invoice = $this->projects->generateInvoice($this->project, array_map(fn ($a) => $a->id, $acceptances), $this->user->id);
        $this->pay($invoice, 120);

        $rows = collect(app(DailyCashReportService::class)->buildReportData(Carbon::now()));
        $this->assertCount(4, $rows, 'three acceptances and one row for the payment');
        $this->assertEqualsWithDelta(300.0, $rows->sum('test_price'), 0.001);
        $this->assertEqualsWithDelta(120.0, $rows->sum('prepayment'), 0.001);
        $this->assertEqualsWithDelta(180.0, $rows->sum('remaining'), 0.001);
        $this->assertSame('Clinic A', $rows->last()['referrer']);

        $summary = app(BillingDashboardService::class)->getSummary(['referrer_id' => $this->referrer->id]);
        $this->assertEqualsWithDelta(120.0, $summary['collected'], 0.001);
        $this->assertEqualsWithDelta(300.0, $summary['revenue'], 0.001);
    }

    public function test_a_statement_shows_the_invoice_once_under_the_project(): void
    {
        $acceptances = $this->acceptances(2);
        $invoice = $this->projects->generateInvoice($this->project, array_map(fn ($a) => $a->id, $acceptances), $this->user->id);
        $this->grant('Billing.Invoices.List Invoices');
        $this->getJson(route('api.invoices.forStatement', ['referrer_id' => $this->referrer->id]))
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.patient_name', 'Staff Screening')
            ->assertJsonPath('data.0.payable_amount', 200);

        $statement = Statement::create(['no' => 'B-1', 'issue_date' => now()->toDateString(), 'referrer_id' => $this->referrer->id]);
        $invoice->update(['statement_id' => $statement->id]);

        $export = app(StatementService::class)->prepareExportData($statement->fresh());
        $this->assertCount(1, $export->invoicesData);
        $this->assertSame('Staff Screening', $export->invoicesData[0]['patient_name']);
        $this->assertSame('Pending', $export->invoicesData[0]['reported_at']);
        $this->assertSame(2, $export->exportOptions['total_samples']);

        $resource = new StatementResource(app(StatementService::class)->loadStatementForResource($statement->fresh()));
        $this->assertCount(1, $resource->toArray(request())['invoices']);
        $this->assertRefused('statement', fn () => $this->projects->removeAcceptance($this->project, $acceptances[0]));
    }

    public function test_the_excel_export_names_the_client_and_the_project(): void
    {
        [$a] = $this->acceptances(1);
        $this->projects->generateInvoice($this->project, [$a->id], $this->user->id);
        $invoices = app(InvoiceService::class)->listAllInvoices(['sort' => ['field' => 'id', 'sort' => 'desc']]);

        $export = new InvoicesExport($invoices);
        $row = array_combine($export->headings(), $export->map($invoices->first())[0]);
        $this->assertSame(['Clinic A', 'Staff Screening'], [$row['Client'], $row['Project']]);
    }

    public function test_the_invoice_list_links_to_the_project_and_finds_it_by_name(): void
    {
        [$a] = $this->acceptances(1);
        $invoice = $this->projects->generateInvoice($this->project, [$a->id], $this->user->id);
        $this->plainInvoice($this->makeAcceptance(project: null));
        $this->grant('Billing.Invoices.List Invoices');

        $this->get(route('invoices.index', ['filters' => ['search' => 'Staff Scr']]))->assertInertia(fn (AssertableInertia $page) => $page
            ->has('invoices.data', 1)
            ->where('invoices.data.0.id', $invoice->id)
            ->where('invoices.data.0.owner_type', 'project')
            ->where('invoices.data.0.owner.id', $this->project->id));

        $latest = app(ReferrerService::class)->getReferrerDetails($this->referrer)['invoices'];
        $this->assertSame([$invoice->id], $latest->pluck('id')->all());
    }

    // ── HTTP ─────────────────────────────────────────────────────────────────

    public function test_every_action_needs_its_permission(): void
    {
        [$a, $b] = $this->acceptances(2);
        $ids = ['acceptance_ids' => [$a->id]];

        $this->get(route('projects.index'))->assertForbidden();
        $this->get(route('projects.show', $this->project))->assertForbidden();
        $this->post(route('projects.store'), ['name' => 'X', 'referrer_id' => $this->referrer->id])->assertForbidden();
        $this->post(route('projects.acceptances.store', $this->project), $ids)->assertForbidden();
        $this->post(route('projects.close', $this->project))->assertForbidden();
        $this->delete(route('projects.destroy', $this->project))->assertForbidden();
        $this->getJson(route('api.projects.list', ['referrer_id' => $this->referrer->id]))->assertForbidden();

        // Seeing the project is not enough to bill it.
        $this->grant('Billing.Projects.View Project');
        $this->post(route('projects.invoices.store', $this->project), $ids)->assertForbidden();
        $this->assertSame(0, Invoice::count());

        $this->grant('Billing.Invoices.Create Invoice');
        $this->post(route('projects.invoices.store', $this->project), $ids)->assertSessionHasNoErrors();
        $this->assertNotNull($a->fresh()->invoice_id);

        // Taking out an invoiced acceptance needs the invoiced permission on top.
        $this->grant('Billing.Projects.Edit Project');
        $this->delete(route('projects.acceptances.destroy', [$this->project, $a]))->assertForbidden();
        $this->delete(route('projects.acceptances.destroy', [$this->project, $b]))->assertSessionHasNoErrors();
        $this->assertNull($b->fresh()->project_id);
    }

    public function test_the_project_page_hides_amounts_without_financial_access(): void
    {
        [$a] = $this->acceptances(1);
        $this->projects->generateInvoice($this->project, [$a->id], $this->user->id);
        $this->grant('Billing.Projects.View Project');

        $this->get(route('projects.show', $this->project))->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Project/Show', false)
            ->has('acceptances', 1)
            ->where('acceptances.0.amount', null)
            ->where('invoices.0.total', null)
            ->where('canGenerateInvoice', false));

        $this->grant('Reception.Financials.View');
        $this->get(route('projects.show', $this->project))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('acceptances.0.amount', 100)
            ->where('invoices.0.total', 100)
            ->where('project.referrer.fullName', 'Clinic A'));
    }

    public function test_project_names_are_unique_per_referrer(): void
    {
        $this->grant('Billing.Projects.Create Project');
        $same = ['name' => 'Staff Screening', 'referrer_id' => $this->referrer->id];

        $this->post(route('projects.store'), $same)->assertSessionHasErrors('name');
        $this->post(route('projects.store'), ['referrer_id' => $this->makeReferrer('Clinic B')->id] + $same)->assertSessionHasNoErrors();
        $this->assertSame(2, Project::where('name', 'Staff Screening')->count());
    }

    public function test_the_ordinary_invoice_form_cannot_touch_project_billing(): void
    {
        [$a, $b] = $this->acceptances(2);
        $this->grant('Billing.Invoices.Create Invoice', 'Billing.Invoices.Edit Invoice');

        $this->post(route('invoices.store'), ['acceptance_id' => $b->id, 'owner_type' => 'referrer', 'owner_id' => $this->referrer->id])
            ->assertSessionHasErrors('acceptance_id');

        $invoice = $this->projects->generateInvoice($this->project, [$a->id], $this->user->id);
        $form = ['owner_type' => 'project', 'owner_id' => $this->project->id, 'status' => 'Waiting', 'subject' => $invoice->subject, 'invoice_items' => [['title' => 'Fee', 'unit_price' => 5, 'qty' => 1]]];
        $this->put(route('invoices.update', $invoice), ['owner_type' => 'referrer', 'owner_id' => $this->referrer->id] + $form)->assertSessionHasErrors('owner_type');

        $this->put(route('invoices.update', $invoice), ['status' => 'Canceled'] + $form)->assertSessionHasNoErrors();
        $this->assertNull($a->fresh()->invoice_id);
        $this->put(route('invoices.update', $invoice), $form)->assertSessionHasErrors('status');
    }

    public function test_a_refused_change_is_shown_as_an_error_not_a_crash(): void
    {
        [$a] = $this->acceptances(1);
        $this->grant('Billing.Projects.Edit Project');

        $this->from('/x')->post(route('projects.close', $this->project))->assertRedirect('/x')->assertSessionHasErrors('message');
        $this->assertSame(ProjectStatus::OPEN, $this->project->fresh()->status);
        $this->assertNotNull($a->fresh());
    }

    public function test_reception_can_pick_open_projects_of_the_chosen_referrer(): void
    {
        $this->makeProject('Theirs', $this->makeReferrer('Clinic B'));
        $this->makeProject('Old', $this->referrer)->update(['status' => ProjectStatus::CLOSED]);
        $this->grant('Reception.Acceptances.Create Acceptance');

        $this->getJson(route('api.projects.list', ['referrer_id' => $this->referrer->id]))
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Staff Screening');
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    private function assertRefused(string $mentions, callable $action): void
    {
        try {
            $action();
        } catch (ProjectException $e) {
            $this->assertStringContainsString($mentions, $e->getMessage());

            return;
        }
        $this->fail('Expected the change to be refused.');
    }

    private function grant(string ...$permissions): void
    {
        foreach ($permissions as $permission) {
            Permission::findOrCreate($permission, 'web');
            $this->user->givePermissionTo($permission);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function makeReferrer(string $name): Referrer
    {
        return Referrer::create([
            'fullName' => $name,
            'phoneNo' => '9'.random_int(1000000, 9999999),
            'billingInfo' => ['name' => "$name Billing", 'vatIn' => 'OM1'],
            'email' => Str::slug($name).'@example.com',
            'reportReceivers' => [],
        ]);
    }

    private function makeProject(string $name, Referrer $referrer): Project
    {
        return Project::create(['name' => $name, 'referrer_id' => $referrer->id, 'status' => ProjectStatus::OPEN]);
    }

    private function makeTest(string $name, TestType $type = TestType::TEST, ?array $extra = null): MethodTest
    {
        $test = Test::create(['name' => $name, 'fullName' => $name, 'code' => Str::slug($name), 'type' => $type, 'status' => true, 'can_merge' => false]);
        $method = Method::create(['name' => "M-$name", 'price' => 100, 'status' => true, 'no_patient' => 1, 'no_sample' => 1, 'turnaround_time' => 3, 'extra' => $extra]);

        return MethodTest::create(['method_id' => $method->id, 'test_id' => $test->id, 'is_default' => true, 'status' => true]);
    }

    /** @return list<Acceptance> */
    private function acceptances(int $count): array
    {
        return array_map(fn () => $this->makeAcceptance(), range(1, $count));
    }

    private function makeAcceptance(
        Project|false|null $project = false,
        AcceptanceStatus $status = AcceptanceStatus::PROCESSING,
        ?Referrer $referrer = null,
        MethodTest|false|null $method = false,
    ): Acceptance {
        $no = Patient::count() + 1;
        $patient = Patient::create([
            'fullName' => "Patient $no", 'idNo' => "ID$no", 'nationality' => 'OM',
            'dateOfBirth' => '1990-01-01', 'gender' => 'male', 'registrar_id' => $this->user->id,
        ]);
        $acceptance = Acceptance::create([
            'referrer_id' => ($referrer ?? $this->referrer)->id,
            'project_id' => $project === false ? $this->project->id : $project?->id,
            'patient_id' => $patient->id,
            'acceptor_id' => $this->user->id,
            'status' => $status,
            'step' => 5,
            'financial_approved' => false,
            'out_patient' => false,
            'waiting_for_pooling' => false,
        ]);
        if ($method !== null) {
            $this->addItem($acceptance, $method ?: $this->vitaminD, 100);
        }

        return $acceptance;
    }

    private function addItem(Acceptance $acceptance, MethodTest $method, float $price, float $discount = 0, ?string $panelId = null): AcceptanceItem
    {
        return AcceptanceItem::create([
            'acceptance_id' => $acceptance->id, 'method_test_id' => $method->id,
            'price' => $price, 'discount' => $discount, 'panel_id' => $panelId,
        ]);
    }

    private function plainInvoice(Acceptance $acceptance): Invoice
    {
        return Invoice::create([
            'owner_type' => 'patient', 'owner_id' => $acceptance->patient_id, 'user_id' => $this->user->id,
            'status' => InvoiceStatus::WAITING_FOR_PAYMENT, 'discount' => 0,
        ]);
    }

    private function pay(Invoice $invoice, float $price): void
    {
        Payment::create([
            'invoice_id' => $invoice->id, 'price' => $price, 'paymentMethod' => PaymentMethod::CASH,
            'cashier_id' => $this->user->id, 'payer_type' => 'referrer', 'payer_id' => $this->referrer->id,
        ]);
    }
}
