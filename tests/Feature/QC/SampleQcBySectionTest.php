<?php

declare(strict_types=1);

namespace Tests\Feature\QC;

use App\Domains\Laboratory\Enums\TestType;
use App\Domains\Laboratory\Models\Method;
use App\Domains\Laboratory\Models\MethodTest;
use App\Domains\Laboratory\Models\SampleType;
use App\Domains\Laboratory\Models\Section;
use App\Domains\Laboratory\Models\SectionGroup;
use App\Domains\Laboratory\Models\SectionWorkflow;
use App\Domains\Laboratory\Models\Test;
use App\Domains\Laboratory\Models\Workflow;
use App\Domains\Reception\Enums\AcceptanceStatus;
use App\Domains\Reception\Models\Acceptance;
use App\Domains\Reception\Models\AcceptanceItem;
use App\Domains\Reception\Models\Patient;
use App\Domains\Reception\Models\Sample;
use App\Domains\User\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Sample QC is limited to the sections a user may open: a sample waiting for QC belongs to the
 * first section of its tests' workflows. Samples going to no section are shown to everyone.
 */
class SampleQcBySectionTest extends TestCase
{
    use RefreshDatabase;

    private SectionGroup $group;

    private Section $sectionA;

    private Section $sectionB;

    private Patient $patient;

    private Acceptance $acceptance;

    private SampleType $sampleType;

    private Sample $sampleA;

    private Sample $sampleB;

    private Sample $sampleUnsectioned;

    private User $registrar;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        $registrar = $this->registrar = User::factory()->create();
        $this->group = SectionGroup::create(['name' => 'Lab', 'active' => true]);
        $this->sectionA = Section::create(['name' => 'Sample QC-seq', 'section_group_id' => $this->group->id, 'active' => true]);
        $this->sectionB = Section::create(['name' => 'Extraction-QF', 'section_group_id' => $this->group->id, 'active' => true]);
        $later = Section::create(['name' => 'Analysis', 'section_group_id' => $this->group->id, 'active' => true]);

        $this->patient = Patient::create([
            'fullName' => 'QC Patient',
            'idNo' => 'QC'.Str::random(6),
            'nationality' => 'OM',
            'dateOfBirth' => '1990-01-01',
            'gender' => 'female',
            'registrar_id' => $registrar->id,
        ]);
        $this->acceptance = Acceptance::create([
            'status' => AcceptanceStatus::SAMPLING,
            'step' => 5,
            'patient_id' => $this->patient->id,
            'acceptor_id' => $registrar->id,
            'financial_approved' => false,
            'out_patient' => false,
            'waiting_for_pooling' => false,
        ]);
        $this->sampleType = SampleType::create(['name' => 'Blood QC', 'orderable' => true, 'required_barcode' => false]);

        // Workflow A goes to section A first (then a later section), workflow B to section B.
        $workflowA = $this->workflow([$this->sectionA, $later]);
        $workflowB = $this->workflow([$this->sectionB]);

        $this->sampleA = $this->pendingSample('BC-A', $workflowA);
        $this->sampleB = $this->pendingSample('BC-B', $workflowB);
        $this->sampleUnsectioned = $this->pendingSample('BC-NONE', null);
    }

    public function test_the_list_shows_only_samples_going_to_the_users_sections_and_unsectioned_ones(): void
    {
        $this->actingAs($this->qcUser([$this->sectionA]))
            ->get(route('qc.samples.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('samples.total', 2)
                ->where('sections', [['id' => $this->sectionA->id, 'name' => 'Sample QC-seq']])
                ->where('filters.section_id', null)
                ->where('sampleTypes', [['id' => $this->sampleType->id, 'name' => 'Blood QC']]));

        $barcodes = $this->listedBarcodes([$this->sectionA]);
        $this->assertEqualsCanonicalizing(['BC-A', 'BC-NONE'], $barcodes);
    }

    public function test_access_to_a_later_section_of_the_workflow_does_not_count(): void
    {
        $analysis = Section::where('name', 'Analysis')->firstOrFail();

        $this->assertSame(['BC-NONE'], $this->listedBarcodes([$analysis]));
    }

    public function test_filtering_by_a_section_lists_only_that_sections_samples(): void
    {
        $user = $this->qcUser([$this->sectionA, $this->sectionB]);

        $this->assertSame(['BC-A'], $this->listedBarcodes(user: $user, sectionId: $this->sectionA->id));
        $this->assertSame(['BC-B'], $this->listedBarcodes(user: $user, sectionId: $this->sectionB->id));
    }

    public function test_filtering_by_a_section_the_user_cannot_open_lists_nothing(): void
    {
        $this->assertSame([], $this->listedBarcodes([$this->sectionA], sectionId: $this->sectionB->id));
    }

    public function test_a_sample_for_another_section_cannot_be_approved_or_rejected(): void
    {
        $this->actingAs($this->qcUser([$this->sectionA]));

        $this->post(route('qc.samples.approve', $this->sampleB))->assertForbidden();
        $this->post(route('qc.samples.reject', $this->sampleB), ['rejection_reason' => 'Clotted'])->assertForbidden();

        $this->assertSame('pending', $this->sampleB->fresh()->qc_status);
    }

    public function test_samples_for_the_users_section_and_unsectioned_ones_can_be_approved(): void
    {
        $this->actingAs($this->qcUser([$this->sectionA]));

        $this->post(route('qc.samples.approve', $this->sampleA))->assertSessionHasNoErrors()->assertRedirect();
        $this->post(route('qc.samples.approve', $this->sampleUnsectioned))->assertRedirect();

        $this->assertSame('approved', $this->sampleA->fresh()->qc_status);
        $this->assertSame('approved', $this->sampleUnsectioned->fresh()->qc_status);
    }

    public function test_the_view_all_permission_lists_every_sample_and_section_without_section_access(): void
    {
        $user = $this->qcUser([], ['QC.Samples.View All Samples']);

        $this->assertEqualsCanonicalizing(['BC-A', 'BC-B', 'BC-NONE'], $this->listedBarcodes(user: $user));
        $this->actingAs($user)->get(route('qc.samples.index'))
            ->assertInertia(fn (Assert $page) => $page->where('sections', [
                ['id' => $this->sectionB->id, 'name' => 'Extraction-QF'],
                ['id' => $this->sectionA->id, 'name' => 'Sample QC-seq'],
            ]));
        $this->assertSame(['BC-B'], $this->listedBarcodes(user: $user, sectionId: $this->sectionB->id));
    }

    public function test_the_view_all_permission_lets_any_sample_be_approved_or_rejected(): void
    {
        $this->actingAs($this->qcUser([$this->sectionA], ['QC.Samples.View All Samples']));

        $this->post(route('qc.samples.approve', $this->sampleB))->assertSessionHasNoErrors()->assertRedirect();
        $this->post(route('qc.samples.reject', $this->sampleA), ['rejection_reason' => 'Clotted'])->assertRedirect();

        $this->assertSame('approved', $this->sampleB->fresh()->qc_status);
        $this->assertSame('rejected', $this->sampleA->fresh()->qc_status);
    }

    public function test_search_matches_barcode_and_patient(): void
    {
        $user = $this->qcUser([$this->sectionA, $this->sectionB]);

        $this->assertSame(['BC-B'], $this->listedBarcodes(user: $user, query: ['search' => 'BC-B']));
        $this->assertEqualsCanonicalizing(
            ['BC-A', 'BC-B', 'BC-NONE'],
            $this->listedBarcodes(user: $user, query: ['search' => 'QC Patient']),
        );
        $this->assertSame([], $this->listedBarcodes(user: $user, query: ['search' => 'nobody']));
    }

    public function test_filter_by_sample_type(): void
    {
        $urine = SampleType::create(['name' => 'Urine QC', 'orderable' => true, 'required_barcode' => false]);
        $this->sampleB->update(['sample_type_id' => $urine->id]);
        $user = $this->qcUser([$this->sectionA, $this->sectionB]);

        $this->assertSame(['BC-B'], $this->listedBarcodes(user: $user, query: ['sample_type_id' => $urine->id]));
        $this->actingAs($user)->get(route('qc.samples.index'))
            ->assertInertia(fn (Assert $page) => $page->where('sampleTypes', [
                ['id' => $this->sampleType->id, 'name' => 'Blood QC'],
                ['id' => $urine->id, 'name' => 'Urine QC'],
            ]));
    }

    public function test_filter_by_collection_dates(): void
    {
        $this->sampleA->update(['collection_date' => '2026-12-01 09:00:00']);
        $this->sampleB->update(['collection_date' => '2026-12-05 23:30:00']);
        $this->sampleUnsectioned->update(['collection_date' => '2026-12-09 08:00:00']);
        $user = $this->qcUser([$this->sectionA, $this->sectionB]);

        $this->assertSame(['BC-B'], $this->listedBarcodes(user: $user, query: ['collected_from' => '2026-12-05', 'collected_to' => '2026-12-05']));
        $this->assertEqualsCanonicalizing(['BC-B', 'BC-NONE'], $this->listedBarcodes(user: $user, query: ['collected_from' => '2026-12-02']));
        $this->assertSame(['BC-A'], $this->listedBarcodes(user: $user, query: ['collected_to' => '2026-12-04']));
    }

    public function test_an_end_date_before_the_start_date_is_refused(): void
    {
        $this->actingAs($this->qcUser([$this->sectionA]))
            ->get(route('qc.samples.index', ['collected_from' => '2026-12-05', 'collected_to' => '2026-12-01']))
            ->assertSessionHasErrors('collected_to');
    }

    /**
     * @param  list<Section>  $sections
     * @return list<string>
     */
    /** @param array<string, mixed> $query */
    private function listedBarcodes(array $sections = [], ?User $user = null, ?int $sectionId = null, array $query = []): array
    {
        $barcodes = [];
        $this->actingAs($user ?? $this->qcUser($sections))
            ->get(route('qc.samples.index', ($sectionId ? ['section_id' => $sectionId] : []) + $query))
            ->assertOk()
            ->assertInertia(function (Assert $page) use (&$barcodes) {
                $barcodes = array_column($page->toArray()['props']['samples']['data'], 'barcode');
            });

        return $barcodes;
    }

    /**
     * @param  list<Section>  $sections
     * @param  list<string>  $extraPermissions
     */
    private function qcUser(array $sections, array $extraPermissions = []): User
    {
        $user = User::factory()->create();
        $permissions = ['QC.Samples.List Samples', 'QC.Samples.Approve Sample', ...$extraPermissions];
        foreach ($sections as $section) {
            $permissions[] = "Sections.{$this->group->id}.Section.{$section->id}";
        }
        foreach ($permissions as $permission) {
            Permission::findOrCreate($permission);
            $user->givePermissionTo($permission);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $user;
    }

    /** @param list<Section> $sections */
    private function workflow(array $sections): Workflow
    {
        $workflow = Workflow::create(['name' => 'WF '.Str::random(4), 'status' => true]);
        foreach ($sections as $order => $section) {
            SectionWorkflow::create([
                'section_id' => $section->id,
                'workflow_id' => $workflow->id,
                'parameters' => [],
                'order' => $order,
            ]);
        }

        return $workflow;
    }

    private function pendingSample(string $barcode, ?Workflow $workflow): Sample
    {
        $test = Test::create([
            'name' => 'Test '.Str::random(4),
            'fullName' => 'Full Test',
            'code' => 'T'.uniqid(),
            'type' => TestType::TEST,
            'status' => true,
            'can_merge' => false,
            'price' => 10,
        ]);
        $method = Method::create([
            'name' => 'Method '.Str::random(4),
            'price' => 0,
            'turnaround_time' => 1,
            'status' => true,
            'no_patient' => 1,
            'no_sample' => 1,
            'workflow_id' => $workflow?->id,
        ]);
        $methodTest = MethodTest::create([
            'method_id' => $method->id,
            'test_id' => $test->id,
            'is_default' => true,
            'status' => true,
        ]);
        $item = AcceptanceItem::create([
            'acceptance_id' => $this->acceptance->id,
            'method_test_id' => $methodTest->id,
            'price' => 10,
            'discount' => 0,
            'reportless' => false,
            'sampleless' => false,
            'no_sample' => 1,
            'customParameters' => [],
            'timeline' => [],
        ]);
        $sample = Sample::create([
            'barcode' => $barcode,
            'patient_id' => $this->patient->id,
            'sample_type_id' => $this->sampleType->id,
            'qc_status' => 'pending',
            'sampler_id' => $this->registrar->id,
        ]);
        $item->samples()->attach($sample->id, ['active' => true]);

        return $sample;
    }
}
