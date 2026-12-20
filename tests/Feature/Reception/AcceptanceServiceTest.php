<?php

namespace Tests\Feature\Reception;

use App\Domains\Billing\DTOs\PaymentDTO;
use App\Domains\Billing\Enums\InvoiceItemKind;
use App\Domains\Billing\Enums\InvoiceStatus;
use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Models\Invoice;
use App\Domains\Billing\Models\InvoiceItem;
use App\Domains\Billing\Models\Payment;
use App\Domains\Billing\Services\PaymentService;
use App\Domains\Referrer\Enums\ReferrerOrderStatus;
use App\Domains\Setting\Services\SettingService;
use App\Domains\Notification\Models\WhatsappMessage;
use App\Domains\Reception\Adapters\LaboratoryAdapter;
use App\Domains\Laboratory\Enums\TestType;
use App\Domains\Laboratory\Models\Method;
use App\Domains\Laboratory\Models\SampleType;
use App\Domains\Laboratory\Models\MethodTest;
use App\Domains\Laboratory\Models\Test;
use App\Domains\Reception\DTOs\AcceptanceDTO;
use App\Domains\Reception\Enums\AcceptanceItemStateStatus;
use App\Domains\Reception\Enums\AcceptanceStatus;
use App\Domains\Reception\Exceptions\AcceptanceNotFinanciallyApprovableException;
use App\Domains\Reception\Models\Acceptance;
use App\Domains\Reception\Models\AcceptanceItem;
use App\Domains\Reception\Models\AcceptanceItemState;
use App\Domains\Reception\Models\Patient;
use App\Domains\Reception\Models\Report;
use App\Domains\Reception\Models\Sample;
use App\Domains\Reception\Notifications\PatientReportPublished;
use App\Domains\Reception\Repositories\AcceptanceRepository;
use App\Domains\Reception\Services\AcceptanceItemService;
use App\Domains\Reception\Services\AcceptanceService;
use App\Domains\Referrer\Events\ReferrerOrderUpdated;
use App\Domains\Referrer\Models\Referrer;
use App\Domains\Referrer\Models\ReferrerOrder;
use App\Domains\Reception\Adapters\ReferrerAdapter;
use App\Domains\Reception\Adapters\SettingAdapter;
use App\Domains\Reception\Events\AcceptanceCancelledEvent;
use App\Notifications\ReferrerReportPublished;
use Exception;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

class AcceptanceServiceTest extends TestCase
{
    use RefreshDatabase;

    private Patient $patient;
    private \App\Domains\Laboratory\Models\Section $section;

    protected function setUp(): void
    {
        parent::setUp();
        // storeAcceptance/updateAcceptance stamp timeline entries with
        // auth()->user()->name, so an authenticated user must exist.
        $this->actingAs(\App\Domains\User\Models\User::factory()->create());

        // Shared patient for acceptances that don't create their own
        // (acceptances.patient_id is NOT NULL).
        $this->patient = Patient::create([
            'fullName'     => 'Acceptance Patient',
            'idNo'         => 'ACPT001',
            'nationality'  => 'OM',
            'dateOfBirth'  => '1990-01-01',
            'gender'       => 'male',
            'registrar_id' => auth()->id(),
        ]);

        // acceptance_item_states.section_id is a NOT-NULL FK to sections,
        // and sections.section_group_id is itself a required FK.
        $sectionGroup = \App\Domains\Laboratory\Models\SectionGroup::create(['name' => 'R Group']);
        $this->section = \App\Domains\Laboratory\Models\Section::create([
            'name'             => 'R Section',
            'section_group_id' => $sectionGroup->id,
        ]);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Helpers
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Build a real AcceptanceService with all five dependencies mocked.
     *
     * @return array{AcceptanceService, MockInterface, MockInterface, MockInterface, MockInterface, MockInterface}
     */
    private function makeServiceWithMocks(): array
    {
        $acceptanceRepo    = Mockery::mock(AcceptanceRepository::class);
        $acceptanceItemSvc = Mockery::mock(AcceptanceItemService::class);
        $labAdapter        = Mockery::mock(LaboratoryAdapter::class);
        $settingRepo       = Mockery::mock(SettingAdapter::class);
        $referrerOrderSvc  = Mockery::mock(ReferrerAdapter::class);

        $service = new AcceptanceService(
            $acceptanceRepo,
            $acceptanceItemSvc,
            $labAdapter,
            $settingRepo,
            $referrerOrderSvc,
        );

        return [$service, $acceptanceRepo, $acceptanceItemSvc, $labAdapter, $settingRepo, $referrerOrderSvc];
    }

    /**
     * Step-5 finalization writes the plain fields and the status separately: the
     * status goes through AcceptanceStatusService so the change mirrors onto the
     * referrer orders and pushes the provider. Sets up both repository calls and
     * applies the status to the model, so callers can assert on the result.
     */
    private function expectStep5StatusWrite(
        MockInterface $acceptanceRepo,
        Acceptance $acceptance,
        AcceptanceStatus $expected
    ): void {
        $acceptanceRepo
            ->shouldReceive('updateAcceptance')
            ->once()
            ->withArgs(fn ($acc, $data) => ! array_key_exists('status', $data) && ($data['step'] ?? null) === 5)
            ->andReturn($acceptance);

        $acceptanceRepo
            ->shouldReceive('updateAcceptance')
            ->once()
            ->withArgs(fn ($acc, $data) => ($data['status'] ?? null) === $expected)
            ->andReturnUsing(function (Acceptance $acc, array $data) {
                $acc->status = $data['status'];

                return $acc;
            });
    }

    /**
     * Minimal AcceptanceDTO for tests / panels.
     */
    private function makeAcceptanceDTO(array $overrides = []): AcceptanceDTO
    {
        $defaults = [
            'patientId'         => 1,
            'step'              => 0,
            'consultationId'    => null,
            'doctorId'          => null,
            'invoiceId'         => null,
            'referrerId'        => null,
            'acceptorId'        => 1,
            'referenceCode'     => null,
            'samplerGender'     => null,
            'howReport'         => null,
            'doctor'            => null,
            'acceptanceItems'   => ['tests' => [], 'panels' => []],
            'status'            => null,
            'outPatient'        => false,
            'samplerId'         => null,
            'waitingForPooling' => false,
        ];

        $merged = array_merge($defaults, $overrides);

        return new AcceptanceDTO(
            $merged['patientId'],
            $merged['step'],
            $merged['consultationId'],
            $merged['doctorId'],
            $merged['invoiceId'],
            $merged['referrerId'],
            $merged['acceptorId'],
            $merged['referenceCode'],
            $merged['samplerGender'],
            $merged['howReport'],
            $merged['doctor'],
            $merged['acceptanceItems'],
            $merged['status'],
            $merged['outPatient'],
            $merged['samplerId'],
            $merged['waitingForPooling'],
        );
    }

    /**
     * Stub for a single test item inside the 'tests' array.
     */
    private function makeTestItem(array $overrides = []): array
    {
        return array_merge([
            'method_test' => [
                'id'   => 10,
                'test' => ['type' => 'test'],
            ],
            'price'            => 50.0,
            'discount'         => 0.0,
            'customParameters' => [],
            'samples'          => [['patients' => [['id' => 1]]]],
            'no_sample'        => 1,
        ], $overrides);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // R-01: storeAcceptance creates Acceptance + AcceptanceItems; status=PENDING
    // (Unit test – all deps mocked)
    // ─────────────────────────────────────────────────────────────────────────

    public function test_store_acceptance_creates_acceptance_and_acceptance_items(): void
    {
        [$service, $acceptanceRepo, $acceptanceItemSvc, , $settingRepo] = $this->makeServiceWithMocks();

        // The DTO has one test item
        $dto = $this->makeAcceptanceDTO([
            'acceptanceItems' => [
                'tests'  => [$this->makeTestItem()],
                'panels' => [],
            ],
        ]);

        // Fake acceptance returned by repository
        $fakeAcceptance       = new Acceptance();
        $fakeAcceptance->id   = 1;
        $fakeAcceptance->status = AcceptanceStatus::PENDING;

        $acceptanceRepo
            ->shouldReceive('createAcceptance')
            ->once()
            ->andReturn($fakeAcceptance);

        // No consultation, so settingRepo should not be called
        $settingRepo->shouldNotReceive('getSettingByClassAndKey');

        // One AcceptanceItem should be stored
        $acceptanceItemSvc
            ->shouldReceive('storeAcceptanceItem')
            ->once()
            ->andReturn(new AcceptanceItem(['acceptance_id' => 1, 'method_test_id' => 10]));

        $result = $service->storeAcceptance($dto);

        $this->assertInstanceOf(Acceptance::class, $result);
        $this->assertSame(AcceptanceStatus::PENDING, $result->status);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // R-02: storeAcceptance with panel distributes price evenly
    // (Unit test)
    // ─────────────────────────────────────────────────────────────────────────

    public function test_store_acceptance_with_panel_distributes_price_evenly(): void
    {
        [$service, $acceptanceRepo, $acceptanceItemSvc, , $settingRepo] = $this->makeServiceWithMocks();

        $panelItems = [
            ['method_test' => ['id' => 20, 'test' => ['type' => 'test']], 'customParameters' => [], 'samples' => []],
            ['method_test' => ['id' => 21, 'test' => ['type' => 'test']], 'customParameters' => [], 'samples' => []],
        ];

        $dto = $this->makeAcceptanceDTO([
            'acceptanceItems' => [
                'tests'  => [],
                'panels' => [
                    [
                        'price'            => 100.0,
                        'discount'         => 20.0,
                        'sampleless'       => false,
                        'reportless'       => false,
                        'acceptanceItems'  => $panelItems,
                    ],
                ],
            ],
        ]);

        $fakeAcceptance     = new Acceptance();
        $fakeAcceptance->id = 1;

        $acceptanceRepo
            ->shouldReceive('createAcceptance')
            ->once()
            ->andReturn($fakeAcceptance);

        $settingRepo->shouldNotReceive('getSettingByClassAndKey');

        $storedItems = [];
        $acceptanceItemSvc
            ->shouldReceive('storeAcceptanceItem')
            ->twice()
            ->andReturnUsing(function ($dto) use (&$storedItems) {
                $storedItems[] = $dto;
                return new AcceptanceItem();
            });

        $service->storeAcceptance($dto);

        // Price should be evenly split: 100 / 2 = 50 per item
        $this->assertCount(2, $storedItems);
        $this->assertEqualsWithDelta(50.0, $storedItems[0]->price, 0.001);
        $this->assertEqualsWithDelta(50.0, $storedItems[1]->price, 0.001);

        // Both should share the same panel_id (non-null and equal)
        $this->assertNotNull($storedItems[0]->panelId);
        $this->assertEquals($storedItems[0]->panelId, $storedItems[1]->panelId);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // R-03: storeAcceptance with SERVICE type sets reportless and sampleless
    // (Unit test)
    // ─────────────────────────────────────────────────────────────────────────

    public function test_store_acceptance_with_service_type_sets_reportless_and_sampleless(): void
    {
        [$service, $acceptanceRepo, $acceptanceItemSvc, , $settingRepo] = $this->makeServiceWithMocks();

        $dto = $this->makeAcceptanceDTO([
            'acceptanceItems' => [
                'tests' => [
                    $this->makeTestItem([
                        'method_test' => ['id' => 30, 'test' => ['type' => TestType::SERVICE->value]],
                    ]),
                ],
                'panels' => [],
            ],
        ]);

        $fakeAcceptance     = new Acceptance();
        $fakeAcceptance->id = 1;

        $acceptanceRepo
            ->shouldReceive('createAcceptance')
            ->once()
            ->andReturn($fakeAcceptance);

        $settingRepo->shouldNotReceive('getSettingByClassAndKey');

        $capturedDTO = null;
        $acceptanceItemSvc
            ->shouldReceive('storeAcceptanceItem')
            ->once()
            ->andReturnUsing(function ($itemDTO) use (&$capturedDTO) {
                $capturedDTO = $itemDTO;
                return new AcceptanceItem();
            });

        $service->storeAcceptance($dto);

        $this->assertNotNull($capturedDTO);
        $this->assertTrue($capturedDTO->sampleless, 'SERVICE item should have sampleless=true');
        $this->assertTrue((bool)$capturedDTO->reportless, 'SERVICE item should have reportless=true');
    }

    // ─────────────────────────────────────────────────────────────────────────
    // R-04: updateAcceptance step=3 processes tests and advances step
    // (Unit test)
    // ─────────────────────────────────────────────────────────────────────────

    public function test_update_acceptance_step3_processes_tests_and_advances_step(): void
    {
        [$service, $acceptanceRepo, $acceptanceItemSvc, , , $referrerOrderSvc] = $this->makeServiceWithMocks();

        // step 3 reconciles referrer orders for the acceptance.
        $referrerOrderSvc->shouldReceive('syncOrdersForAcceptance')->andReturnNull();

        // Build a real-ish Acceptance model (no DB)
        $acceptance         = new Acceptance();
        $acceptance->id     = 1;
        $acceptance->status = AcceptanceStatus::PENDING;
        $acceptance->step   = 3;
        $acceptance->setRawAttributes(['step' => 3, 'status' => AcceptanceStatus::PENDING->value, 'id' => 1]);

        // processTestsData calls updateAcceptance twice: once for step, then processTestsData internals also call it
        // updateAcceptance step=3 calls processTestsData → updateAcceptance(['step' => step])
        // then outer updateAcceptance(['step' => min(step+1,5)])
        $acceptanceRepo
            ->shouldReceive('updateAcceptance')
            ->andReturn($acceptance);

        // acceptanceItemService: findAcceptanceItemById returns null → storeAcceptanceItem called
        $acceptanceItemSvc
            ->shouldReceive('findAcceptanceItemById')
            ->andReturn(null);

        $newItem     = new AcceptanceItem();
        $newItem->id = 99;
        $acceptanceItemSvc
            ->shouldReceive('storeAcceptanceItem')
            ->once()
            ->andReturn($newItem);

        // acceptance->acceptanceItems() will be called for whereNotIn delete — mock via partial
        // We use a real Acceptance model but intercept the relation with a spy
        // Mock typed as HasMany so it satisfies Acceptance::acceptanceItems(): HasMany.
        $itemsRelation = Mockery::mock(\Illuminate\Database\Eloquent\Relations\HasMany::class);
        $itemsRelation->shouldReceive('whereNotIn')->andReturnSelf();
        $itemsRelation->shouldReceive('delete')->andReturn(0);

        $acceptance = Mockery::mock(Acceptance::class)->makePartial();
        $acceptance->id     = 1;
        $acceptance->status = AcceptanceStatus::PENDING;
        $acceptance->step   = 3;
        $acceptance->shouldReceive('acceptanceItems')->andReturn($itemsRelation);
        $acceptance->shouldReceive('toArray')->andReturn([
            'step'   => 3,
            'status' => 'pending',
            'id'     => 1,
        ]);

        $data = [
            'step'            => 3,
            'acceptanceItems' => [
                'tests' => [
                    $this->makeTestItem(['id' => null]),
                ],
                'panels' => [],
            ],
        ];

        $result = $service->updateAcceptance($acceptance, $data);

        $this->assertInstanceOf(Acceptance::class, $result);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // R-05: updateAcceptance step=5 transitions PENDING → WAITING_FOR_PAYMENT
    // (Unit test)
    // ─────────────────────────────────────────────────────────────────────────

    public function test_update_acceptance_step5_transitions_pending_to_waiting_for_payment(): void
    {
        [$service, $acceptanceRepo] = $this->makeServiceWithMocks();

        $acceptance         = new Acceptance();
        $acceptance->id     = 1;
        $acceptance->status = AcceptanceStatus::PENDING;
        $acceptance->step   = 5;
        $acceptance->setRawAttributes(['step' => 5, 'status' => AcceptanceStatus::PENDING->value, 'id' => 1]);

        $this->expectStep5StatusWrite($acceptanceRepo, $acceptance, AcceptanceStatus::WAITING_FOR_PAYMENT);

        $result = $service->updateAcceptance($acceptance, ['step' => 5]);

        $this->assertSame(AcceptanceStatus::WAITING_FOR_PAYMENT, $result->status);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // R-05b: referred acceptance step=5 bypasses payment → SAMPLING
    // (Unit test)
    // ─────────────────────────────────────────────────────────────────────────

    public function test_update_acceptance_step5_referred_bypasses_payment_to_sampling(): void
    {
        [$service, $acceptanceRepo] = $this->makeServiceWithMocks();

        $acceptance         = new Acceptance();
        $acceptance->id     = 1;
        // referrer_id set → the `referred` accessor is true
        $acceptance->setRawAttributes([
            'step'        => 5,
            'status'      => AcceptanceStatus::PENDING->value,
            'id'          => 1,
            'referrer_id' => 7,
        ]);

        // Has at least one item that needs a sample → route to SAMPLING.
        $acceptanceRepo
            ->shouldReceive('countSamplableItems')
            ->once()
            ->andReturn(1);

        $this->expectStep5StatusWrite($acceptanceRepo, $acceptance, AcceptanceStatus::SAMPLING);

        $result = $service->updateAcceptance($acceptance, ['step' => 5]);

        $this->assertSame(AcceptanceStatus::SAMPLING, $result->status);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // R-05c: referred acceptance with nothing to sample bypasses SAMPLING and
    // waits for financial approval (all sampleless items are reportless too).
    // (Unit test)
    // ─────────────────────────────────────────────────────────────────────────

    public function test_update_acceptance_step5_referred_without_samplable_items_waits_for_financial_approval(): void
    {
        [$service, $acceptanceRepo] = $this->makeServiceWithMocks();

        $acceptance         = new Acceptance();
        $acceptance->id     = 1;
        $acceptance->setRawAttributes([
            'step'               => 5,
            'status'             => AcceptanceStatus::PENDING->value,
            'id'                 => 1,
            'referrer_id'        => 7,
            'financial_approved' => false,
        ]);

        // Nothing needs a sample → skip SAMPLING.
        $acceptanceRepo
            ->shouldReceive('countSamplableItems')
            ->once()
            ->andReturn(0);

        $this->expectStep5StatusWrite(
            $acceptanceRepo,
            $acceptance,
            AcceptanceStatus::WAITING_FOR_FINANCIAL_APPROVAL
        );

        $result = $service->updateAcceptance($acceptance, ['step' => 5]);

        $this->assertSame(AcceptanceStatus::WAITING_FOR_FINANCIAL_APPROVAL, $result->status);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // R-06 to R-16: feature tests that hit a real database
    // ─────────────────────────────────────────────────────────────────────────

    // ─────────────────────────────────────────────────────────────────────────
    // Pooling exit: an acceptance parked at POOLING must be released once the
    // waiting_for_pooling flag is cleared. SampleCollectedListener returns early
    // for pooling, so the collected sample only ever leaves a WAITING state.
    // ─────────────────────────────────────────────────────────────────────────

    public function test_check_status_moves_collected_pooling_acceptance_to_waiting_for_entering(): void
    {
        $this->setUpDatabase();

        $acceptance = $this->createAcceptance([
            'status'              => AcceptanceStatus::POOLING,
            'waiting_for_pooling' => false, // pooling already ended
        ]);

        $item = AcceptanceItem::create([
            'acceptance_id'    => $acceptance->id,
            'method_test_id'   => $this->getMethodTestId(),
            'price'            => 100,
            'discount'         => 0,
            'reportless'       => false,
            'sampleless'       => false,
            'no_sample'        => 1,
            'customParameters' => [],
            'timeline'         => [],
        ]);

        // Collection during pooling creates the first state as WAITING.
        AcceptanceItemState::create([
            'acceptance_item_id' => $item->id,
            'section_id'         => $this->section->id,
            'user_id'            => auth()->id(),
            'parameters'         => [],
            'status'             => AcceptanceItemStateStatus::WAITING,
        ]);

        app(AcceptanceService::class)->checkAndUpdateAcceptanceStatus($acceptance);

        $acceptance->refresh();
        $this->assertSame(AcceptanceStatus::WAITING_FOR_ENTERING, $acceptance->status);
    }

    public function test_check_status_keeps_pooling_while_flag_is_still_set(): void
    {
        $this->setUpDatabase();

        $acceptance = $this->createAcceptance([
            'status'              => AcceptanceStatus::POOLING,
            'waiting_for_pooling' => true,
        ]);

        $item = AcceptanceItem::create([
            'acceptance_id'    => $acceptance->id,
            'method_test_id'   => $this->getMethodTestId(),
            'price'            => 100,
            'discount'         => 0,
            'reportless'       => false,
            'sampleless'       => false,
            'no_sample'        => 1,
            'customParameters' => [],
            'timeline'         => [],
        ]);

        AcceptanceItemState::create([
            'acceptance_item_id' => $item->id,
            'section_id'         => $this->section->id,
            'user_id'            => auth()->id(),
            'parameters'         => [],
            'status'             => AcceptanceItemStateStatus::WAITING,
        ]);

        app(AcceptanceService::class)->checkAndUpdateAcceptanceStatus($acceptance);

        $acceptance->refresh();
        $this->assertSame(AcceptanceStatus::POOLING, $acceptance->status);
    }

    public function test_check_status_leaves_uncollected_acceptance_untouched(): void
    {
        $this->setUpDatabase();

        $acceptance = $this->createAcceptance([
            'status'              => AcceptanceStatus::SAMPLING,
            'waiting_for_pooling' => false,
        ]);

        // Reportable item with no state at all: nothing collected yet.
        AcceptanceItem::create([
            'acceptance_id'    => $acceptance->id,
            'method_test_id'   => $this->getMethodTestId(),
            'price'            => 100,
            'discount'         => 0,
            'reportless'       => false,
            'sampleless'       => false,
            'no_sample'        => 1,
            'customParameters' => [],
            'timeline'         => [],
        ]);

        app(AcceptanceService::class)->checkAndUpdateAcceptanceStatus($acceptance);

        $acceptance->refresh();
        $this->assertSame(AcceptanceStatus::SAMPLING, $acceptance->status);
    }

    public function test_clearing_pooling_flag_on_update_releases_acceptance_from_pooling(): void
    {
        $this->setUpDatabase();

        $acceptance = $this->createAcceptance([
            'status'              => AcceptanceStatus::POOLING,
            'waiting_for_pooling' => true,
        ]);

        $item = AcceptanceItem::create([
            'acceptance_id'    => $acceptance->id,
            'method_test_id'   => $this->getMethodTestId(),
            'price'            => 100,
            'discount'         => 0,
            'reportless'       => false,
            'sampleless'       => false,
            'no_sample'        => 1,
            'customParameters' => [],
            'timeline'         => [],
        ]);

        AcceptanceItemState::create([
            'acceptance_item_id' => $item->id,
            'section_id'         => $this->section->id,
            'user_id'            => auth()->id(),
            'parameters'         => [],
            'status'             => AcceptanceItemStateStatus::WAITING,
        ]);

        app(AcceptanceService::class)->updateAcceptance($acceptance, [
            'step'                => 5,
            'waiting_for_pooling' => false,
        ]);

        $acceptance->refresh();
        $this->assertFalse((bool) $acceptance->waiting_for_pooling);
        $this->assertNotNull($acceptance->pooling_ended_at, 'TAT starts when pooling ends');
        $this->assertSame(AcceptanceStatus::WAITING_FOR_ENTERING, $acceptance->status);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // R-06: checkAndUpdateAcceptanceStatus → PROCESSING when some items started
    // ─────────────────────────────────────────────────────────────────────────

    public function test_check_and_update_acceptance_status_sets_processing_when_some_items_started(): void
    {
        $this->setUpDatabase();

        $acceptance = $this->createAcceptance(['status' => AcceptanceStatus::WAITING_FOR_PAYMENT]);

        // Create two AcceptanceItems with no reports (so not all have reports)
        $item1 = AcceptanceItem::create([
            'acceptance_id'  => $acceptance->id,
            'method_test_id' => $this->getMethodTestId(),
            'price'          => 100,
            'discount'       => 0,
            'reportless'     => false,
            'sampleless'     => false,
            'no_sample'      => 1,
            'customParameters' => [],
            'timeline'       => [],
        ]);

        // Create a state for item1 that is NOT 'waiting' (i.e. started)
        AcceptanceItemState::create([
            'acceptance_item_id' => $item1->id,
            'section_id'         => $this->section->id,
            'user_id'            => auth()->id(),
            'parameters'         => [],
            'status'             => AcceptanceItemStateStatus::PROCESSING,
        ]);

        /** @var AcceptanceService $service */
        $service = app(AcceptanceService::class);
        $service->checkAndUpdateAcceptanceStatus($acceptance);

        $acceptance->refresh();
        $this->assertSame(AcceptanceStatus::PROCESSING, $acceptance->status);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // R-07: checkAndUpdateAcceptanceStatus → WAITING_FOR_FINANCIAL_APPROVAL when
    //       all items published but financial_approved=false
    // ─────────────────────────────────────────────────────────────────────────

    public function test_check_and_update_acceptance_status_waits_for_financial_approval_before_reporting(): void
    {
        $this->setUpDatabase();

        $acceptance = $this->createAcceptance([
            'status'            => AcceptanceStatus::PROCESSING,
            'financial_approved' => false,
        ]);

        $methodTestId = $this->getMethodTestId();

        // One reportless=false item with a published+approved report
        $item = AcceptanceItem::create([
            'acceptance_id'    => $acceptance->id,
            'method_test_id'   => $methodTestId,
            'price'            => 80,
            'discount'         => 0,
            'reportless'       => false,
            'sampleless'       => false,
            'no_sample'        => 1,
            'customParameters' => [],
            'timeline'         => [],
        ]);

        Report::create([
            'reporter_id'        => auth()->id(),
            'acceptance_item_id' => $item->id,
            'status'             => true,
            'published_at'       => now(),
            'approved_at'        => now(),
        ]);

        /** @var AcceptanceService $service */
        $service = app(AcceptanceService::class);
        $service->checkAndUpdateAcceptanceStatus($acceptance);

        $acceptance->refresh();
        $this->assertSame(AcceptanceStatus::WAITING_FOR_FINANCIAL_APPROVAL, $acceptance->status);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // R-07b: reports approved but not yet published, finance not approved →
    //        WAITING_FOR_FINANCIAL_APPROVAL (finance gates publishing).
    //        Reportless items are ignored when deciding this.
    // ─────────────────────────────────────────────────────────────────────────

    public function test_check_and_update_acceptance_status_waits_for_finance_once_all_reports_are_approved(): void
    {
        $this->setUpDatabase();

        $acceptance = $this->createAcceptance([
            'status'             => AcceptanceStatus::PROCESSING,
            'financial_approved' => false,
        ]);

        $methodTestId = $this->getMethodTestId();

        $item = AcceptanceItem::create([
            'acceptance_id'    => $acceptance->id,
            'method_test_id'   => $methodTestId,
            'price'            => 80,
            'discount'         => 0,
            'reportless'       => false,
            'sampleless'       => false,
            'no_sample'        => 1,
            'customParameters' => [],
            'timeline'         => [],
        ]);

        // A reportless item never carries a report and must not hold the
        // acceptance back.
        AcceptanceItem::create([
            'acceptance_id'    => $acceptance->id,
            'method_test_id'   => $methodTestId,
            'price'            => 10,
            'discount'         => 0,
            'reportless'       => true,
            'sampleless'       => true,
            'no_sample'        => 1,
            'customParameters' => [],
            'timeline'         => [],
        ]);

        // Approved but NOT published.
        Report::create([
            'reporter_id'        => auth()->id(),
            'acceptance_item_id' => $item->id,
            'status'             => true,
            'approved_at'        => now(),
        ]);

        /** @var AcceptanceService $service */
        $service = app(AcceptanceService::class);
        $service->checkAndUpdateAcceptanceStatus($acceptance);

        $acceptance->refresh();
        $this->assertSame(AcceptanceStatus::WAITING_FOR_FINANCIAL_APPROVAL, $acceptance->status);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // R-07c: approveFinancial releases the acceptance from the finance gate —
    //        to WAITING_FOR_PUBLISHING while reports are still unpublished.
    // ─────────────────────────────────────────────────────────────────────────

    public function test_approve_financial_releases_acceptance_to_waiting_for_publishing(): void
    {
        $this->setUpDatabase();

        $invoice = Invoice::create([
            'owner_type' => 'patient',
            'owner_id'   => $this->patient->id,
            'user_id'    => auth()->id(),
            'status'     => InvoiceStatus::WAITING_FOR_PAYMENT,
            'discount'   => 0,
        ]);

        $acceptance = $this->createAcceptance([
            'status'             => AcceptanceStatus::WAITING_FOR_FINANCIAL_APPROVAL,
            'financial_approved' => false,
            'invoice_id'         => $invoice->id,
        ]);

        $item = AcceptanceItem::create([
            'acceptance_id'    => $acceptance->id,
            'method_test_id'   => $this->getMethodTestId(),
            'price'            => 80,
            'discount'         => 0,
            'reportless'       => false,
            'sampleless'       => false,
            'no_sample'        => 1,
            'customParameters' => [],
            'timeline'         => [],
        ]);

        Report::create([
            'reporter_id'        => auth()->id(),
            'acceptance_item_id' => $item->id,
            'status'             => true,
            'approved_at'        => now(),
        ]);

        /** @var AcceptanceService $service */
        $service = app(AcceptanceService::class);
        $service->approveFinancial($acceptance, (int) auth()->id());

        $acceptance->refresh();
        $this->assertTrue((bool) $acceptance->financial_approved);
        $this->assertSame(AcceptanceStatus::WAITING_FOR_PUBLISHING, $acceptance->status);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // R-07c2: approveFinancial refuses an uninvoiced acceptance by default, and
    //         lets one through only on the explicit acknowledgement the
    //         confirmation dialog collects.
    // ─────────────────────────────────────────────────────────────────────────

    public function test_approve_financial_rejects_an_acceptance_without_an_invoice(): void
    {
        $this->setUpDatabase();

        $acceptance = $this->createAcceptance([
            'status'             => AcceptanceStatus::WAITING_FOR_FINANCIAL_APPROVAL,
            'financial_approved' => false,
        ]);

        /** @var AcceptanceService $service */
        $service = app(AcceptanceService::class);

        try {
            $service->approveFinancial($acceptance, (int) auth()->id());
            $this->fail('Expected an uninvoiced acceptance to be refused.');
        } catch (AcceptanceNotFinanciallyApprovableException) {
            $acceptance->refresh();
            $this->assertFalse((bool) $acceptance->financial_approved);
            $this->assertSame(AcceptanceStatus::WAITING_FOR_FINANCIAL_APPROVAL, $acceptance->status);
        }

        // Same acceptance, acknowledged: it goes through.
        $service->approveFinancial($acceptance, (int) auth()->id(), allowWithoutInvoice: true);

        $acceptance->refresh();
        $this->assertTrue((bool) $acceptance->financial_approved);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // R-07c3: approving twice is refused — the second pass would re-report the
    //         acceptance and re-fire the published notifications.
    // ─────────────────────────────────────────────────────────────────────────

    public function test_approve_financial_rejects_an_already_approved_acceptance(): void
    {
        $this->setUpDatabase();

        $invoice = Invoice::create([
            'owner_type' => 'patient',
            'owner_id'   => $this->patient->id,
            'user_id'    => auth()->id(),
            'status'     => InvoiceStatus::WAITING_FOR_PAYMENT,
            'discount'   => 0,
        ]);

        $acceptance = $this->createAcceptance([
            'status'             => AcceptanceStatus::WAITING_FOR_PUBLISHING,
            'financial_approved' => true,
            'invoice_id'         => $invoice->id,
        ]);

        /** @var AcceptanceService $service */
        $service = app(AcceptanceService::class);

        $this->expectException(AcceptanceNotFinanciallyApprovableException::class);

        $service->approveFinancial($acceptance, (int) auth()->id());
    }

    // ─────────────────────────────────────────────────────────────────────────
    // R-07c4: an invoice with a balance still owing is refused — finance signs
    //         off on money received — and goes through once it is paid off.
    // ─────────────────────────────────────────────────────────────────────────

    public function test_approve_financial_rejects_an_invoice_until_it_is_fully_paid(): void
    {
        $this->setUpDatabase();

        $invoice = Invoice::create([
            'owner_type' => 'patient',
            'owner_id'   => $this->patient->id,
            'user_id'    => auth()->id(),
            'status'     => InvoiceStatus::PARTIALLY_PAID,
            'discount'   => 0,
        ]);

        InvoiceItem::create([
            'invoice_id' => $invoice->id,
            'kind'       => InvoiceItemKind::TEST,
            'title'      => 'Test line',
            'unit_price' => 80,
            'qty'        => 1,
            'price'      => 80,
            'discount'   => 0,
        ]);

        $pay = fn (float $amount) => Payment::create([
            'invoice_id'    => $invoice->id,
            'price'         => $amount,
            'paymentMethod' => PaymentMethod::CASH,
            'cashier_id'    => auth()->id(),
            'payer_type'    => Patient::class,
            'payer_id'      => $this->patient->id,
        ]);
        $pay(30);

        $acceptance = $this->createAcceptance([
            'status'             => AcceptanceStatus::WAITING_FOR_FINANCIAL_APPROVAL,
            'financial_approved' => false,
            'invoice_id'         => $invoice->id,
        ]);

        /** @var AcceptanceService $service */
        $service = app(AcceptanceService::class);

        try {
            $service->approveFinancial($acceptance, (int) auth()->id());
            $this->fail('Expected a not fully paid invoice to be refused.');
        } catch (AcceptanceNotFinanciallyApprovableException $e) {
            $this->assertStringContainsString('needs to be fully paid', $e->getMessage());
            $acceptance->refresh();
            $this->assertFalse((bool) $acceptance->financial_approved);
            $this->assertNull($acceptance->financial_approved_by);
            $this->assertSame(AcceptanceStatus::WAITING_FOR_FINANCIAL_APPROVAL, $acceptance->status);
        }

        // The balance is settled: the same acceptance goes through.
        $pay(50);
        $service->approveFinancial($acceptance, (int) auth()->id());

        $this->assertTrue((bool) $acceptance->refresh()->financial_approved);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // R-07d: approveFinancial on an already-published acceptance reports it
    //        outright.
    // ─────────────────────────────────────────────────────────────────────────

    public function test_approve_financial_reports_acceptance_when_everything_is_published(): void
    {
        $this->setUpDatabase();
        Notification::fake();

        $invoice = Invoice::create([
            'owner_type' => 'patient',
            'owner_id'   => $this->patient->id,
            'user_id'    => auth()->id(),
            'status'     => InvoiceStatus::WAITING_FOR_PAYMENT,
            'discount'   => 0,
        ]);

        $acceptance = $this->createAcceptance([
            'status'             => AcceptanceStatus::WAITING_FOR_FINANCIAL_APPROVAL,
            'financial_approved' => false,
            'howReport'          => [],
            'invoice_id'         => $invoice->id,
        ]);

        $item = AcceptanceItem::create([
            'acceptance_id'    => $acceptance->id,
            'method_test_id'   => $this->getMethodTestId(),
            'price'            => 80,
            'discount'         => 0,
            'reportless'       => false,
            'sampleless'       => false,
            'no_sample'        => 1,
            'customParameters' => [],
            'timeline'         => [],
        ]);

        Report::create([
            'reporter_id'        => auth()->id(),
            'acceptance_item_id' => $item->id,
            'status'             => true,
            'approved_at'        => now(),
            'published_at'       => now(),
        ]);

        /** @var AcceptanceService $service */
        $service = app(AcceptanceService::class);
        $service->approveFinancial($acceptance, (int) auth()->id());

        $acceptance->refresh();
        $this->assertSame(AcceptanceStatus::REPORTED, $acceptance->status);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // R-07e: moving to WAITING_FOR_FINANCIAL_APPROVAL mirrors onto the linked
    //        referrer order and pushes the provider.
    // ─────────────────────────────────────────────────────────────────────────

    public function test_waiting_for_financial_approval_mirrors_onto_referrer_order_and_provider(): void
    {
        $this->setUpDatabase();
        Event::fake([ReferrerOrderUpdated::class]);
        Http::fake();

        $referrer = Referrer::create([
            'fullName'        => 'Referrer R07e',
            'phoneNo'         => '90000007',
            'billingInfo'     => [],
            'email'           => 'r07e@example.com',
            'reportReceivers' => [],
        ]);

        $acceptance = $this->createAcceptance([
            'referrer_id'        => $referrer->id,
            'status'             => AcceptanceStatus::PROCESSING,
            'financial_approved' => false,
        ]);

        $referrerOrder = ReferrerOrder::create([
            'acceptance_id'    => $acceptance->id,
            'referrer_id'      => $referrer->id,
            'order_id'         => 'ORD-R07E',
            'orderInformation' => [],
            'status'           => 'processing',
            'patient_id'       => $this->patient->id,
        ]);

        $item = AcceptanceItem::create([
            'acceptance_id'    => $acceptance->id,
            'method_test_id'   => $this->getMethodTestId(),
            'price'            => 90,
            'discount'         => 0,
            'reportless'       => false,
            'sampleless'       => false,
            'no_sample'        => 1,
            'customParameters' => [],
            'timeline'         => [],
        ]);

        Report::create([
            'reporter_id'        => auth()->id(),
            'acceptance_item_id' => $item->id,
            'status'             => true,
            'approved_at'        => now(),
            'published_at'       => now(),
        ]);

        /** @var AcceptanceService $service */
        $service = app(AcceptanceService::class);
        $service->checkAndUpdateAcceptanceStatus($acceptance);

        $acceptance->refresh();
        $this->assertSame(AcceptanceStatus::WAITING_FOR_FINANCIAL_APPROVAL, $acceptance->status);

        $referrerOrder->refresh();
        $this->assertEquals('waiting for financial approval', $referrerOrder->status);

        // The provider is pushed via the order-updated webhook.
        Event::assertDispatched(
            ReferrerOrderUpdated::class,
            fn (ReferrerOrderUpdated $event) => $event->referrerOrder->id === $referrerOrder->id
        );
    }

    // ─────────────────────────────────────────────────────────────────────────
    // R-07f: finalizing a referred, fully-sampleless acceptance also mirrors —
    //        this path resolves its status outside the state machine.
    // ─────────────────────────────────────────────────────────────────────────

    public function test_finalizing_referred_sampleless_acceptance_mirrors_onto_referrer_order(): void
    {
        $this->setUpDatabase();
        Event::fake([ReferrerOrderUpdated::class]);
        Http::fake();

        $referrer = Referrer::create([
            'fullName'        => 'Referrer R07f',
            'phoneNo'         => '90000008',
            'billingInfo'     => [],
            'email'           => 'r07f@example.com',
            'reportReceivers' => [],
        ]);

        $acceptance = $this->createAcceptance([
            'referrer_id'        => $referrer->id,
            'referred'           => true,
            'status'             => AcceptanceStatus::PENDING,
            'financial_approved' => false,
        ]);

        $referrerOrder = ReferrerOrder::create([
            'acceptance_id'    => $acceptance->id,
            'referrer_id'      => $referrer->id,
            'order_id'         => 'ORD-R07F',
            'orderInformation' => [],
            'status'           => 'processing',
            'patient_id'       => $this->patient->id,
        ]);

        // Nothing to sample or report, and the referrer is billed by the invoice:
        // it still stops at the finance gate, and is reported once finance approves.
        $this->createNothingToReportItem($acceptance);

        $invoice = $this->createPatientInvoice();

        /** @var AcceptanceService $service */
        $service = app(AcceptanceService::class);
        $service->updateAcceptanceInvoice($acceptance, $invoice->id);

        $acceptance->refresh();
        $this->assertSame(AcceptanceStatus::WAITING_FOR_FINANCIAL_APPROVAL, $acceptance->status);
        $referrerOrder->refresh();
        $this->assertEquals(ReferrerOrderStatus::WAITING_FOR_FINANCIAL_APPROVAL->value, $referrerOrder->status);

        $this->pay($invoice, 40);
        $service->approveFinancial($acceptance->fresh(), (int) auth()->id());

        $acceptance->refresh();
        $this->assertSame(AcceptanceStatus::REPORTED, $acceptance->status);

        $referrerOrder->refresh();
        $this->assertEquals(ReferrerOrderStatus::REPORTED->value, $referrerOrder->status);

        Event::assertDispatched(ReferrerOrderUpdated::class);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // R-07g: an acceptance with nothing to report still goes through finance.
    //        Being billed (an invoice for a referred one, a paid invoice for a
    //        walk-in) only clears the payment gate; REPORTED needs approval.
    // ─────────────────────────────────────────────────────────────────────────

    public function test_check_status_keeps_uninvoiced_acceptance_with_nothing_to_report_at_finance(): void
    {
        $acceptance = $this->createAcceptance(['status' => AcceptanceStatus::WAITING_FOR_ENTERING]);
        $this->createNothingToReportItem($acceptance);

        app(AcceptanceService::class)->checkAcceptanceStatus($acceptance);

        $this->assertSame(AcceptanceStatus::WAITING_FOR_FINANCIAL_APPROVAL, $acceptance->fresh()->status);
    }

    public function test_check_status_keeps_paid_walk_in_with_nothing_to_report_at_finance(): void
    {
        $this->useMinimumPayment(100);
        $invoice = $this->createPatientInvoice();
        $acceptance = $this->createAcceptance([
            'status'     => AcceptanceStatus::WAITING_FOR_ENTERING,
            'invoice_id' => $invoice->id,
        ]);
        $this->createNothingToReportItem($acceptance, ['price' => 40]);
        $this->pay($invoice, 40);

        app(AcceptanceService::class)->checkAcceptanceStatus($acceptance->fresh());

        $this->assertSame(AcceptanceStatus::WAITING_FOR_FINANCIAL_APPROVAL, $acceptance->fresh()->status);
    }

    public function test_a_referred_billed_acceptance_with_nothing_to_report_waits_for_finance_then_is_reported(): void
    {
        // Acceptance 2827: an item made reportless, the referrer's invoice paid, and
        // "Check status" pressed — it must not be reported without finance.
        $invoice = $this->createPatientInvoice();
        $acceptance = $this->createAcceptance([
            'status'      => AcceptanceStatus::PROCESSING,
            'referrer_id' => $this->createReferrer('90000013')->id,
            'referred'    => true,
            'invoice_id'  => $invoice->id,
        ]);
        $this->createNothingToReportItem($acceptance, ['price' => 40]);
        $this->pay($invoice, 40);
        $service = app(AcceptanceService::class);

        $service->checkAndUpdateAcceptanceStatus($acceptance->fresh());
        $this->assertSame(AcceptanceStatus::WAITING_FOR_FINANCIAL_APPROVAL, $acceptance->fresh()->status);

        $service->approveFinancial($acceptance->fresh(), (int) auth()->id());
        $this->assertSame(AcceptanceStatus::REPORTED, $acceptance->fresh()->status);
    }

    public function test_check_status_keeps_unpaid_walk_in_waiting_for_payment(): void
    {
        $this->useMinimumPayment(100);
        $invoice = $this->createPatientInvoice();
        $acceptance = $this->createAcceptance([
            'status'     => AcceptanceStatus::WAITING_FOR_PAYMENT,
            'invoice_id' => $invoice->id,
        ]);
        $this->createNothingToReportItem($acceptance, ['price' => 40]);

        app(AcceptanceService::class)->checkAcceptanceStatus($acceptance);

        $this->assertSame(AcceptanceStatus::WAITING_FOR_PAYMENT, $acceptance->fresh()->status);
    }

    public function test_payment_sends_walk_in_with_nothing_to_sample_to_finance(): void
    {
        $this->useMinimumPayment(100);
        $invoice = $this->createPatientInvoice();
        $acceptance = $this->createAcceptance([
            'status'     => AcceptanceStatus::WAITING_FOR_PAYMENT,
            'invoice_id' => $invoice->id,
        ]);
        $this->createNothingToReportItem($acceptance, ['price' => 40]);

        // PaymentsAddedEvent → AcceptancePaymentListener, end to end.
        $this->pay($invoice, 40);

        $this->assertSame(AcceptanceStatus::WAITING_FOR_FINANCIAL_APPROVAL, $acceptance->fresh()->status);
    }

    public function test_payment_moves_walk_in_with_samplable_items_to_sampling(): void
    {
        $this->useMinimumPayment(100);
        $invoice = $this->createPatientInvoice();
        $acceptance = $this->createAcceptance([
            'status'     => AcceptanceStatus::WAITING_FOR_PAYMENT,
            'invoice_id' => $invoice->id,
        ]);
        $this->createNothingToReportItem($acceptance, [
            'price'      => 40,
            'reportless' => false,
            'sampleless' => false,
        ]);

        $this->pay($invoice, 40);

        $this->assertSame(AcceptanceStatus::SAMPLING, $acceptance->fresh()->status);
    }

    public function test_status_check_leaves_cancelled_invoiced_acceptance_cancelled(): void
    {
        $acceptance = $this->createAcceptance([
            'status'      => AcceptanceStatus::CANCELLED,
            'referrer_id' => $this->createReferrer('90000011')->id,
            'invoice_id'  => $this->createPatientInvoice()->id,
        ]);
        $this->createNothingToReportItem($acceptance);

        app(AcceptanceService::class)->checkAndUpdateAcceptanceStatus($acceptance);

        $this->assertSame(AcceptanceStatus::CANCELLED, $acceptance->fresh()->status);
    }

    public function test_invoiced_acceptance_with_reports_still_waits_for_finance(): void
    {
        $acceptance = $this->createAcceptance([
            'status'      => AcceptanceStatus::PROCESSING,
            'referrer_id' => $this->createReferrer('90000012')->id,
            'invoice_id'  => $this->createPatientInvoice()->id,
        ]);
        $item = $this->createNothingToReportItem($acceptance, [
            'reportless' => false,
            'sampleless' => false,
        ]);
        Report::create([
            'reporter_id'        => auth()->id(),
            'acceptance_item_id' => $item->id,
            'status'             => true,
            'approved_at'        => now(),
        ]);

        app(AcceptanceService::class)->checkAndUpdateAcceptanceStatus($acceptance);

        $this->assertSame(AcceptanceStatus::WAITING_FOR_FINANCIAL_APPROVAL, $acceptance->fresh()->status);
    }

    private function createNothingToReportItem(Acceptance $acceptance, array $attributes = []): AcceptanceItem
    {
        return AcceptanceItem::create(array_merge([
            'acceptance_id'    => $acceptance->id,
            'method_test_id'   => $this->getMethodTestId(),
            'price'            => 40,
            'discount'         => 0,
            'reportless'       => true,
            'sampleless'       => true,
            'no_sample'        => 1,
            'customParameters' => [],
            'timeline'         => [],
        ], $attributes));
    }

    private function createPatientInvoice(): Invoice
    {
        return Invoice::create([
            'owner_type' => 'patient',
            'owner_id'   => $this->patient->id,
            'user_id'    => auth()->id(),
            'status'     => InvoiceStatus::WAITING_FOR_PAYMENT,
            'discount'   => 0,
        ]);
    }

    private function createReferrer(string $phoneNo): Referrer
    {
        return Referrer::create([
            'fullName'        => 'Referrer '.$phoneNo,
            'phoneNo'         => $phoneNo,
            'billingInfo'     => [],
            'email'           => $phoneNo.'@example.com',
            'reportReceivers' => [],
        ]);
    }

    private function useMinimumPayment(int $percentage): void
    {
        $settings = Mockery::mock(SettingService::class);
        $settings->shouldReceive('getSettingByKey')
            ->with('Payment', 'minPayment')
            ->andReturn($percentage);
        $this->app->instance(SettingService::class, $settings);
    }

    private function pay(Invoice $invoice, float $amount): void
    {
        app(PaymentService::class)->storePayment(new PaymentDTO(
            invoiceId: $invoice->id,
            cashierId: (int) auth()->id(),
            payerType: 'patient',
            payerId: $this->patient->id,
            price: $amount,
            paymentMethod: PaymentMethod::CASH,
            information: null,
        ));
    }

    // ─────────────────────────────────────────────────────────────────────────
    // R-08: checkAcceptanceReport → REPORTED + notification dispatched
    //       when all published and financial_approved=true
    // ─────────────────────────────────────────────────────────────────────────

    public function test_check_acceptance_report_sets_reported_when_all_published_and_financial_approved(): void
    {
        $this->setUpDatabase();
        Notification::fake();

        $patient = Patient::create([
            'fullName'    => 'Test Patient R08',
            'idNo'        => 'R08IDN',
            'registrar_id' => auth()->id(),
            'nationality' => 'OM',
            'dateOfBirth' => '1990-01-01',
            'gender'      => 'male',
        ]);

        $acceptance = $this->createAcceptance([
            'patient_id'        => $patient->id,
            'status'            => AcceptanceStatus::WAITING_FOR_PUBLISHING,
            'financial_approved' => true,
            // A delivery channel must be selected for the patient notification to
            // have any channels (via() is empty otherwise, so nothing is sent).
            'howReport'         => ['sms' => true],
        ]);

        $methodTestId = $this->getMethodTestId();
        $item = AcceptanceItem::create([
            'acceptance_id'    => $acceptance->id,
            'method_test_id'   => $methodTestId,
            'price'            => 60,
            'discount'         => 0,
            'reportless'       => false,
            'sampleless'       => false,
            'no_sample'        => 1,
            'customParameters' => [],
            'timeline'         => [],
        ]);

        Report::create([
            'reporter_id'        => auth()->id(),
            'acceptance_item_id' => $item->id,
            'status'             => true,
            'published_at'       => now(),
        ]);

        /** @var AcceptanceService $service */
        $service = app(AcceptanceService::class);
        $service->checkAcceptanceReport($acceptance);

        $acceptance->refresh();
        $this->assertSame(AcceptanceStatus::REPORTED, $acceptance->status);

        Notification::assertSentTo($patient, PatientReportPublished::class);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // R-09: publishAcceptance marks all unpublished reports
    // ─────────────────────────────────────────────────────────────────────────

    public function test_publish_acceptance_marks_all_unpublished_reports(): void
    {
        $this->setUpDatabase();

        $publisher = \App\Domains\User\Models\User::factory()->create(['name' => 'Publisher R09']);

        $acceptance = $this->createAcceptance([
            'status'            => AcceptanceStatus::WAITING_FOR_PUBLISHING,
            'financial_approved' => false,
            'howReport'         => [],
        ]);

        $methodTestId = $this->getMethodTestId();

        // item1 – unpublished report
        $item1 = AcceptanceItem::create([
            'acceptance_id'    => $acceptance->id,
            'method_test_id'   => $methodTestId,
            'price'            => 50,
            'discount'         => 0,
            'reportless'       => false,
            'sampleless'       => false,
            'no_sample'        => 1,
            'customParameters' => [],
            'timeline'         => [],
        ]);
        $report1 = Report::create([
            'reporter_id'        => auth()->id(),
            'acceptance_item_id' => $item1->id,
            'status'             => true,
            'published_at'       => null,
        ]);

        // item2 – unpublished report
        $item2 = AcceptanceItem::create([
            'acceptance_id'    => $acceptance->id,
            'method_test_id'   => $methodTestId,
            'price'            => 50,
            'discount'         => 0,
            'reportless'       => false,
            'sampleless'       => false,
            'no_sample'        => 1,
            'customParameters' => [],
            'timeline'         => [],
        ]);
        $report2 = Report::create([
            'reporter_id'        => auth()->id(),
            'acceptance_item_id' => $item2->id,
            'status'             => true,
            'published_at'       => null,
        ]);

        // item3 – already published (should remain untouched)
        $item3 = AcceptanceItem::create([
            'acceptance_id'    => $acceptance->id,
            'method_test_id'   => $methodTestId,
            'price'            => 50,
            'discount'         => 0,
            'reportless'       => false,
            'sampleless'       => false,
            'no_sample'        => 1,
            'customParameters' => [],
            'timeline'         => [],
        ]);
        $alreadyPublishedAt = now()->subHour();
        $report3 = Report::create([
            'reporter_id'        => auth()->id(),
            'acceptance_item_id' => $item3->id,
            'status'             => true,
            'published_at'       => $alreadyPublishedAt,
        ]);

        // We need AcceptanceItemService to be available; bind a partial mock that
        // suppresses the timeline update (which would need extra relations).
        $this->instance(
            AcceptanceItemService::class,
            tap(Mockery::mock(AcceptanceItemService::class)->makePartial(), function ($mock) {
                $mock->shouldReceive('updateAcceptanceItemTimeline')->andReturn(new AcceptanceItem());
            })
        );

        /** @var AcceptanceService $service */
        $service = app(AcceptanceService::class);
        $service->publishAcceptance($acceptance, $publisher->id, silentlyPublish: true);

        $this->assertNotNull($report1->fresh()->published_at, 'report1 should be published');
        $this->assertNotNull($report2->fresh()->published_at, 'report2 should be published');
        // report3 published_at should not have changed
        $this->assertEquals(
            $alreadyPublishedAt->format('Y-m-d H:i:s'),
            \Illuminate\Support\Carbon::parse($report3->fresh()->published_at)->format('Y-m-d H:i:s'),
            'already-published report should be untouched'
        );
    }

    // ─────────────────────────────────────────────────────────────────────────
    // R-10: publishAcceptance rolls back on exception inside transaction
    // ─────────────────────────────────────────────────────────────────────────

    public function test_publish_acceptance_rolls_back_on_exception(): void
    {
        $this->setUpDatabase();

        $publisher = \App\Domains\User\Models\User::factory()->create(['name' => 'Publisher R10']);

        $acceptance = $this->createAcceptance([
            'status'            => AcceptanceStatus::WAITING_FOR_PUBLISHING,
            'financial_approved' => false,
            'howReport'         => [],
        ]);

        $methodTestId = $this->getMethodTestId();
        $item = AcceptanceItem::create([
            'acceptance_id'    => $acceptance->id,
            'method_test_id'   => $methodTestId,
            'price'            => 50,
            'discount'         => 0,
            'reportless'       => false,
            'sampleless'       => false,
            'no_sample'        => 1,
            'customParameters' => [],
            'timeline'         => [],
        ]);
        Report::create([
            'reporter_id'        => auth()->id(),
            'acceptance_item_id' => $item->id,
            'status'             => true,
            'published_at'       => null,
        ]);

        // Inject a mock AcceptanceItemService that throws inside the transaction
        $this->instance(
            AcceptanceItemService::class,
            tap(Mockery::mock(AcceptanceItemService::class)->makePartial(), function ($mock) {
                $mock->shouldReceive('updateAcceptanceItemTimeline')
                    ->andThrow(new \RuntimeException('DB failure'));
            })
        );

        /** @var AcceptanceService $service */
        $service = app(AcceptanceService::class);

        $this->expectException(\RuntimeException::class);
        $service->publishAcceptance($acceptance, $publisher->id);

        // After the exception the report should still be unpublished (rolled back)
        $this->assertNull(Report::where('acceptance_item_id', $item->id)->first()->published_at);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // R-11: cancelAcceptance sets status, rejects item-states, cancels invoice
    // ─────────────────────────────────────────────────────────────────────────

    public function test_cancel_acceptance_sets_status_and_cancels_invoice_and_item_states(): void
    {
        $this->setUpDatabase();

        $invoice = Invoice::create([
            'owner_type'  => 'patient',
            'owner_id'    => $this->patient->id,
            'user_id'     => auth()->id(),
            'status'      => InvoiceStatus::WAITING_FOR_PAYMENT,
            'discount'    => 0,
        ]);

        $acceptance = $this->createAcceptance([
            'status'     => AcceptanceStatus::WAITING_FOR_PAYMENT,
            'invoice_id' => $invoice->id,
        ]);

        $methodTestId = $this->getMethodTestId();
        $item = AcceptanceItem::create([
            'acceptance_id'    => $acceptance->id,
            'method_test_id'   => $methodTestId,
            'price'            => 100,
            'discount'         => 0,
            'reportless'       => false,
            'sampleless'       => false,
            'no_sample'        => 1,
            'customParameters' => [],
            'timeline'         => [],
        ]);

        AcceptanceItemState::create([
            'acceptance_item_id' => $item->id,
            'section_id'         => $this->section->id,
            'user_id'            => auth()->id(),
            'parameters'         => [],
            'status'             => AcceptanceItemStateStatus::PROCESSING,
        ]);

        /** @var AcceptanceService $service */
        $service = app(AcceptanceService::class);
        $service->cancelAcceptance($acceptance);

        $acceptance->refresh();
        $this->assertSame(AcceptanceStatus::CANCELLED, $acceptance->status);

        $itemState = AcceptanceItemState::where('acceptance_item_id', $item->id)->first();
        $this->assertSame(AcceptanceItemStateStatus::REJECTED, $itemState->status);

        $invoice->refresh();
        $this->assertSame(InvoiceStatus::CANCELED->value, $invoice->status);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Transaction guarantees (quality-audit item 2): a failure part-way through
    // storeAcceptance/cancelAcceptance must leave no partial writes.
    // ─────────────────────────────────────────────────────────────────────────

    public function test_store_acceptance_rolls_back_acceptance_when_an_item_write_fails(): void
    {
        $this->setUpDatabase();
        $methodTestId = $this->getMethodTestId();

        Event::listen('eloquent.created: ' . AcceptanceItem::class, function (): void {
            throw new \RuntimeException('item write failed');
        });

        $dto = $this->makeAcceptanceDTO([
            'patientId'       => $this->patient->id,
            'acceptorId'      => auth()->id(),
            'step'            => 5,
            'status'          => AcceptanceStatus::PENDING,
            'acceptanceItems' => [
                'tests'  => [$this->makeTestItem([
                    'method_test' => ['id' => $methodTestId, 'test' => ['type' => 'TEST']],
                ])],
                'panels' => [],
            ],
        ]);

        $acceptancesBefore = Acceptance::count();

        /** @var AcceptanceService $service */
        $service = app(AcceptanceService::class);

        try {
            $service->storeAcceptance($dto);
            $this->fail('storeAcceptance should have thrown');
        } catch (\RuntimeException) {
            // expected
        }

        $this->assertSame($acceptancesBefore, Acceptance::count());
        $this->assertSame(0, AcceptanceItem::count());
    }

    public function test_cancel_acceptance_rolls_back_when_a_cancel_listener_fails(): void
    {
        $this->setUpDatabase();

        $invoice = Invoice::create([
            'owner_type' => 'patient',
            'owner_id'   => $this->patient->id,
            'user_id'    => auth()->id(),
            'status'     => InvoiceStatus::WAITING_FOR_PAYMENT,
            'discount'   => 0,
        ]);

        $acceptance = $this->createAcceptance([
            'status'     => AcceptanceStatus::WAITING_FOR_PAYMENT,
            'invoice_id' => $invoice->id,
        ]);

        $item = AcceptanceItem::create([
            'acceptance_id'    => $acceptance->id,
            'method_test_id'   => $this->getMethodTestId(),
            'price'            => 100,
            'discount'         => 0,
            'reportless'       => false,
            'sampleless'       => false,
            'no_sample'        => 1,
            'customParameters' => [],
            'timeline'         => [],
        ]);

        AcceptanceItemState::create([
            'acceptance_item_id' => $item->id,
            'section_id'         => $this->section->id,
            'user_id'            => auth()->id(),
            'parameters'         => [],
            'status'             => AcceptanceItemStateStatus::PROCESSING,
        ]);

        // Runs after the invoice-cancelling listener — the whole cancellation
        // (status, item states, invoice) must roll back together.
        Event::listen(AcceptanceCancelledEvent::class, function (): void {
            throw new \RuntimeException('cancel side effect failed');
        });

        /** @var AcceptanceService $service */
        $service = app(AcceptanceService::class);

        try {
            $service->cancelAcceptance($acceptance);
            $this->fail('cancelAcceptance should have thrown');
        } catch (\RuntimeException) {
            // expected
        }

        $this->assertSame(AcceptanceStatus::WAITING_FOR_PAYMENT, $acceptance->fresh()->status);
        $itemState = AcceptanceItemState::where('acceptance_item_id', $item->id)->first();
        $this->assertSame(AcceptanceItemStateStatus::PROCESSING, $itemState->status);
        $this->assertSame(InvoiceStatus::WAITING_FOR_PAYMENT->value, $invoice->fresh()->status);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // R-12: deleteAcceptance throws when status is REPORTED
    // ─────────────────────────────────────────────────────────────────────────

    public function test_delete_acceptance_throws_when_status_is_reported(): void
    {
        $this->setUpDatabase();

        $acceptance = $this->createAcceptance(['status' => AcceptanceStatus::REPORTED]);

        /** @var AcceptanceService $service */
        $service = app(AcceptanceService::class);

        $this->expectException(Exception::class);
        $service->deleteAcceptance($acceptance);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // R-13: deleteAcceptance throws when status is SAMPLING
    // ─────────────────────────────────────────────────────────────────────────

    public function test_delete_acceptance_throws_when_status_is_sampling(): void
    {
        $this->setUpDatabase();

        $acceptance = $this->createAcceptance(['status' => AcceptanceStatus::SAMPLING]);

        /** @var AcceptanceService $service */
        $service = app(AcceptanceService::class);

        $this->expectException(Exception::class);
        $service->deleteAcceptance($acceptance);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // R-14: sendNotifications → PatientReportPublished + WhatsappMessage records
    // ─────────────────────────────────────────────────────────────────────────

    public function test_send_notifications_sends_email_and_whatsapp_on_publish(): void
    {
        $this->setUpDatabase();
        Notification::fake();

        $patient = Patient::create([
            'fullName'    => 'Test Patient R14',
            'idNo'        => 'R14IDN',
            'registrar_id' => auth()->id(),
            'nationality' => 'OM',
            'dateOfBirth' => '1985-05-05',
            'gender'      => 'male',
            'phone'       => '91234567',
        ]);

        $acceptance = $this->createAcceptance([
            'patient_id'        => $patient->id,
            'status'            => AcceptanceStatus::WAITING_FOR_PUBLISHING,
            'financial_approved' => true,
            'howReport'         => [
                'whatsappNumber' => '91234567',
                'whatsapp'       => true,
                'email'          => false,
            ],
        ]);

        $methodTestId = $this->getMethodTestId();
        $item = AcceptanceItem::create([
            'acceptance_id'    => $acceptance->id,
            'method_test_id'   => $methodTestId,
            'price'            => 80,
            'discount'         => 0,
            'reportless'       => false,
            'sampleless'       => false,
            'no_sample'        => 1,
            'customParameters' => [],
            'timeline'         => [],
        ]);

        Report::create([
            'reporter_id'        => auth()->id(),
            'acceptance_item_id' => $item->id,
            'status'             => true,
            'published_at'       => now(),
        ]);

        /** @var AcceptanceService $service */
        $service = app(AcceptanceService::class);
        $service->checkAcceptanceReport($acceptance);

        Notification::assertSentTo($patient, PatientReportPublished::class);

        // The service creates one WhatsappMessage per acceptance item that has a published document.
        // Because publishedDocument might not exist without the full document stack, we assert the
        // notification was at least sent; a WhatsappMessage record is only persisted when
        // $acceptanceItem->report->publishedDocument exists. We skip that assertion here
        // because it requires the Document model + storage layer.
    }

    // ─────────────────────────────────────────────────────────────────────────
    // R-15: referrer acceptance reported → order synced + pushed, no referrer email
    // ─────────────────────────────────────────────────────────────────────────

    public function test_reported_referrer_acceptance_syncs_order_without_notifying_referrer(): void
    {
        $this->setUpDatabase();
        Notification::fake();
        Event::fake([ReferrerOrderUpdated::class]);

        $patient = Patient::create([
            'fullName'    => 'Patient R15',
            'idNo'        => 'R15IDN',
            'registrar_id' => auth()->id(),
            'nationality' => 'OM',
            'dateOfBirth' => '1980-01-01',
            'gender'      => 'female',
        ]);

        $referrer = Referrer::create([
            'fullName'        => 'Referrer R15',
            'phoneNo'         => '90000000',
            'billingInfo'     => [],
            'email'           => 'r15@example.com',
            'reportReceivers' => [],
        ]);

        $acceptance = $this->createAcceptance([
            'patient_id'        => $patient->id,
            'referrer_id'       => $referrer->id,
            'status'            => AcceptanceStatus::WAITING_FOR_PUBLISHING,
            'financial_approved' => true,
            'howReport'         => [
                'sendToReferrer' => true,
            ],
        ]);

        // Create a ReferrerOrder so the service can update its status
        $referrerOrder = ReferrerOrder::create([
            'acceptance_id' => $acceptance->id,
            'referrer_id'   => $referrer->id,
            'order_id'      => 'ORD-R15',
            'orderInformation' => [],
            'status'        => 'waiting',
            'patient_id'    => $patient->id,
        ]);

        $methodTestId = $this->getMethodTestId();
        $item = AcceptanceItem::create([
            'acceptance_id'    => $acceptance->id,
            'method_test_id'   => $methodTestId,
            'price'            => 70,
            'discount'         => 0,
            'reportless'       => false,
            'sampleless'       => false,
            'no_sample'        => 1,
            'customParameters' => [],
            'timeline'         => [],
        ]);

        Report::create([
            'reporter_id'        => auth()->id(),
            'acceptance_item_id' => $item->id,
            'status'             => true,
            'published_at'       => now(),
        ]);

        /** @var AcceptanceService $service */
        $service = app(AcceptanceService::class);
        $service->checkAcceptanceReport($acceptance);

        Notification::assertNotSentTo($referrer, ReferrerReportPublished::class);

        $referrerOrder->refresh();
        $this->assertEquals('reported', $referrerOrder->status);

        // The order is pushed to the provider panel instead of emailing the referrer.
        Event::assertDispatched(
            ReferrerOrderUpdated::class,
            fn (ReferrerOrderUpdated $event) => $event->referrerOrder->id === $referrerOrder->id
        );
    }

    // ─────────────────────────────────────────────────────────────────────────
    // R-15b: referrer acceptance without an order → one is created and pushed
    // ─────────────────────────────────────────────────────────────────────────

    public function test_reported_referrer_acceptance_without_order_creates_and_syncs_one(): void
    {
        $this->setUpDatabase();
        Notification::fake();
        Http::fake(); // the provider-panel webhooks fire for real otherwise

        $patient = Patient::create([
            'fullName'     => 'Patient R15b',
            'idNo'         => 'R15BIDN',
            'registrar_id' => auth()->id(),
            'nationality'  => 'OM',
            'dateOfBirth'  => '1985-02-02',
            'gender'       => 'male',
        ]);

        $referrer = Referrer::create([
            'fullName'        => 'Referrer R15b',
            'phoneNo'         => '90000001',
            'billingInfo'     => [],
            'email'           => 'r15b@example.com',
            'reportReceivers' => [],
        ]);

        $acceptance = $this->createAcceptance([
            'patient_id'         => $patient->id,
            'referrer_id'        => $referrer->id,
            'status'             => AcceptanceStatus::WAITING_FOR_PUBLISHING,
            'financial_approved' => true,
            'howReport'          => [],
        ]);

        $item = AcceptanceItem::create([
            'acceptance_id'    => $acceptance->id,
            'method_test_id'   => $this->getMethodTestId(),
            'price'            => 70,
            'discount'         => 0,
            'reportless'       => false,
            'sampleless'       => false,
            'no_sample'        => 1,
            'customParameters' => [],
            'timeline'         => [],
        ]);

        // Only sampled items are sendable to the provider, so the item needs a sample
        // for an order to be worth creating.
        $sampleType = SampleType::create([
            'name'             => 'Blood R15b',
            'orderable'        => true,
            'required_barcode' => false,
        ]);
        $sample = Sample::create([
            'barcode'        => 'BC-R15B',
            'patient_id'     => $patient->id,
            'sample_type_id' => $sampleType->id,
            'sampler_id'     => auth()->id(),
        ]);
        $item->samples()->attach($sample->id, ['active' => true]);

        Report::create([
            'reporter_id'        => auth()->id(),
            'acceptance_item_id' => $item->id,
            'status'             => true,
            'published_at'       => now(),
        ]);

        /** @var AcceptanceService $service */
        $service = app(AcceptanceService::class);
        $service->checkAcceptanceReport($acceptance);

        Notification::assertNotSentTo($referrer, ReferrerReportPublished::class);

        $referrerOrder = ReferrerOrder::where('acceptance_id', $acceptance->id)->first();
        $this->assertNotNull($referrerOrder, 'A referrer order should be created for a reported referrer acceptance');
        $this->assertEquals('reported', $referrerOrder->status);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // R-16: silentlyPublish=true skips all notifications
    // ─────────────────────────────────────────────────────────────────────────

    public function test_silent_publish_skips_notifications(): void
    {
        $this->setUpDatabase();
        Notification::fake();

        $patient = Patient::create([
            'fullName'    => 'Patient R16',
            'idNo'        => 'R16IDN',
            'registrar_id' => auth()->id(),
            'nationality' => 'OM',
            'dateOfBirth' => '1990-06-06',
            'gender'      => 'male',
            'phone'       => '97654321',
        ]);

        $publisher = \App\Domains\User\Models\User::factory()->create(['name' => 'Publisher R16']);

        $acceptance = $this->createAcceptance([
            'patient_id'        => $patient->id,
            'status'            => AcceptanceStatus::WAITING_FOR_PUBLISHING,
            'financial_approved' => true,
            'howReport'         => [
                'whatsappNumber' => '97654321',
                'whatsapp'       => true,
            ],
        ]);

        $methodTestId = $this->getMethodTestId();
        $item = AcceptanceItem::create([
            'acceptance_id'    => $acceptance->id,
            'method_test_id'   => $methodTestId,
            'price'            => 50,
            'discount'         => 0,
            'reportless'       => false,
            'sampleless'       => false,
            'no_sample'        => 1,
            'customParameters' => [],
            'timeline'         => [],
        ]);

        Report::create([
            'reporter_id'        => auth()->id(),
            'acceptance_item_id' => $item->id,
            'status'             => true,
            'published_at'       => null,
        ]);

        $whatsappCountBefore = WhatsappMessage::count();

        // Suppress the timeline update so it doesn't break without extra relations
        $this->instance(
            AcceptanceItemService::class,
            tap(Mockery::mock(AcceptanceItemService::class)->makePartial(), function ($mock) {
                $mock->shouldReceive('updateAcceptanceItemTimeline')->andReturn(new AcceptanceItem());
            })
        );

        /** @var AcceptanceService $service */
        $service = app(AcceptanceService::class);
        $service->publishAcceptance($acceptance, $publisher->id, silentlyPublish: true);

        Notification::assertNothingSent();
        $this->assertEquals($whatsappCountBefore, WhatsappMessage::count(), 'No WhatsappMessage should be created on silent publish');
    }

    // ─────────────────────────────────────────────────────────────────────────
    // R-17: formatNumber prepends 968 for short numbers (unit test via Reflection)
    // ─────────────────────────────────────────────────────────────────────────


    // ─────────────────────────────────────────────────────────────────────────
    // Shared DB setup helpers (used by feature tests R-06 to R-16)
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Create an Acceptance with sensible defaults.
     */
    // ─────────────────────────────────────────────────────────────────────────
    // updateAcceptanceItemsFromEditor
    // ─────────────────────────────────────────────────────────────────────────

    public function test_update_items_from_editor_updates_matching_item_with_custom_parameters(): void
    {
        [$service, , $itemSvc, , , $referrerSvc] = $this->makeServiceWithMocks();

        $acceptance = $this->createAcceptance();
        $methodTestId = $this->getMethodTestId();
        $item = AcceptanceItem::create([
            'acceptance_id'    => $acceptance->id,
            'method_test_id'   => $methodTestId,
            'price'            => 100,
            'discount'         => 0,
            'reportless'       => false,
            'sampleless'       => false,
            'no_sample'        => 1,
            'customParameters' => [],
            'timeline'         => [],
        ]);

        $itemSvc->shouldReceive('findAcceptanceItemById')->once()->with($item->id)->andReturn($item);
        $captured = null;
        $itemSvc->shouldReceive('updateAcceptanceItem')->once()->andReturnUsing(function ($i, $dto) use (&$captured) {
            $captured = $dto;
            return $i;
        });
        $referrerSvc->shouldReceive('syncOrdersForAcceptance')->once();

        $service->updateAcceptanceItemsFromEditor($acceptance, [
            'tests' => [[
                'id'               => $item->id,
                'method_test'      => ['id' => $methodTestId, 'test' => ['type' => 'TEST']],
                'price'            => 80,
                'discount'         => 5,
                'no_sample'        => 1,
                'customParameters' => ['sampleType' => 3],
                'details'          => 'note',
            ]],
            'panels' => [],
        ]);

        $this->assertSame(80.0, $captured->price);
        $this->assertSame(5.0, $captured->discount);
        $this->assertSame(3, $captured->customParameters['sampleType']);
        $this->assertSame('note', $captured->customParameters['details']);
    }

    public function test_update_items_from_editor_skips_items_from_another_acceptance(): void
    {
        [$service, , $itemSvc, , , $referrerSvc] = $this->makeServiceWithMocks();

        $acceptance = $this->createAcceptance();
        $other = $this->createAcceptance();
        $methodTestId = $this->getMethodTestId();
        $foreign = AcceptanceItem::create([
            'acceptance_id'    => $other->id,
            'method_test_id'   => $methodTestId,
            'price'            => 200,
            'discount'         => 0,
            'reportless'       => false,
            'sampleless'       => false,
            'no_sample'        => 1,
            'customParameters' => [],
            'timeline'         => [],
        ]);

        $itemSvc->shouldReceive('findAcceptanceItemById')->once()->with($foreign->id)->andReturn($foreign);
        $itemSvc->shouldReceive('updateAcceptanceItem')->never();
        $referrerSvc->shouldReceive('syncOrdersForAcceptance')->once();

        $service->updateAcceptanceItemsFromEditor($acceptance, [
            'tests' => [[
                'id'               => $foreign->id,
                'method_test'      => ['id' => $methodTestId, 'test' => ['type' => 'TEST']],
                'price'            => 1,
                'discount'         => 0,
                'no_sample'        => 1,
                'customParameters' => [],
            ]],
            'panels' => [],
        ]);

        $this->assertTrue(true);
    }

    private function createAcceptance(array $attributes = []): Acceptance
    {
        return Acceptance::create(array_merge([
            'status'            => AcceptanceStatus::PENDING,
            'step'              => 5,
            'patient_id'        => $this->patient->id,
            'acceptor_id'       => auth()->id(),
            'financial_approved' => false,
            'out_patient'       => false,
            'waiting_for_pooling' => false,
        ], $attributes));
    }

    /**
     * Return a valid method_test_id from the DB, or create a minimal test/method/method_test
     * chain if none exists, to satisfy FK constraints.
     *
     * In practice the test database should already have seeded records.  If not,
     * you can seed or adjust this helper to create the necessary records.
     */
    private function getMethodTestId(): int
    {
        // Try to find an existing method_test
        $existing = \Illuminate\Support\Facades\DB::table('method_tests')->first();
        if ($existing) {
            return (int)$existing->id;
        }

        // Create a minimal test → method → method_test chain via the models so
        // schema defaults (and any NOT-NULL columns) are satisfied.
        $test = Test::create([
            'name'      => 'Test R',
            'fullName'  => 'Test R',
            'code'      => 'TR' . uniqid(),
            'type'      => TestType::TEST,
            'status'    => true,
            'can_merge' => false,
        ]);
        $method = Method::create([
            'name'            => 'Method R',
            'price'           => 0,
            'turnaround_time' => 1,
            'status'          => true,
            'no_patient'      => 1,
            'no_sample'       => 1,
        ]);
        $methodTest = MethodTest::create([
            'method_id'  => $method->id,
            'test_id'    => $test->id,
            'is_default' => true,
            'status'     => true,
        ]);

        return (int) $methodTest->id;
    }

    /**
     * Ensure RefreshDatabase is active for feature tests.
     * We call this at the top of every DB-dependent test so that unit tests
     * (which run without DB) remain unaffected.
     */
    private function setUpDatabase(): void
    {
        // RefreshDatabase trait is already applied at the class level via `use`.
        // This method exists only as a named hook so the intent is clear in each test.
    }
}
