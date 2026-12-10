<?php

namespace Tests\Feature\Notification;

use App\Domains\Document\Enums\DocumentTag;
use App\Domains\Document\Models\Document;
use App\Domains\Laboratory\Enums\TestType;
use App\Domains\Laboratory\Models\Method;
use App\Domains\Laboratory\Models\MethodTest;
use App\Domains\Laboratory\Models\Test;
use App\Domains\Notification\Models\WhatsappMessage;
use App\Domains\Reception\Enums\AcceptanceStatus;
use App\Domains\Reception\Models\Acceptance;
use App\Domains\Reception\Models\AcceptanceItem;
use App\Domains\Reception\Models\Patient;
use App\Domains\Reception\Models\Report;
use App\Domains\Reception\Services\AcceptanceItemService;
use App\Domains\Reception\Services\AcceptanceService;
use App\Domains\User\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Mockery;
use Tests\TestCase;

class AcceptanceNotificationTest extends TestCase
{
    use RefreshDatabase;

    private Patient $patient;

    private MethodTest $methodTest;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->patient = Patient::create([
            'fullName' => 'Notify Test Patient',
            'idNo' => 'NTY001',
            'nationality' => 'OM',
            'dateOfBirth' => '1990-01-01',
            'gender' => 'male',
            'phone' => '91234567',
            'registrar_id' => $this->user->id,
        ]);

        $method = Method::create([
            'name' => 'Notify Method',
            'price' => 0,
            'turnaround_time' => 1,
            'status' => true,
        ]);

        $test = Test::create([
            'name' => 'Notify Test',
            'fullName' => 'Notify Test',
            'code' => 'NTY001',
            'type' => TestType::TEST,
            'status' => true,
            'can_merge' => false,
        ]);

        $this->methodTest = MethodTest::create([
            'method_id' => $method->id,
            'test_id' => $test->id,
            'is_default' => true,
            'status' => true,
        ]);

        // Suppress AcceptanceItemService timeline calls to avoid extra dependencies
        $this->instance(
            AcceptanceItemService::class,
            tap(Mockery::mock(AcceptanceItemService::class)->makePartial(), function ($m) {
                $m->shouldReceive('updateAcceptanceItemTimeline')->andReturn(new AcceptanceItem);
            })
        );
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    private function createAcceptance(array $howReport = []): Acceptance
    {
        return Acceptance::create([
            'patient_id' => $this->patient->id,
            'acceptor_id' => $this->user->id,
            'status' => AcceptanceStatus::WAITING_FOR_PUBLISHING,
            'step' => 5,
            'financial_approved' => true,
            'out_patient' => false,
            'waiting_for_pooling' => false,
            'howReport' => $howReport,
        ]);
    }

    private function addPublishedItem(Acceptance $acceptance): AcceptanceItem
    {
        $item = AcceptanceItem::create([
            'acceptance_id' => $acceptance->id,
            'method_test_id' => $this->methodTest->id,
            'price' => 50,
            'discount' => 0,
            'reportless' => false,
            'sampleless' => false,
            'no_sample' => 1,
            'customParameters' => [],
            'timeline' => [],
        ]);

        $report = Report::create([
            'acceptance_item_id' => $item->id,
            'reporter_id' => $this->user->id,
            'status' => true,
            'published_at' => now(),
        ]);

        // Create the published document so the notification code can access ->hash
        Document::create([
            'related_type' => Report::class,
            'related_id' => $report->id,
            'owner_type' => Acceptance::class,
            'owner_id' => $acceptance->id,
            'tag' => DocumentTag::PUBLISHED,
            'hash' => 'hash-'.uniqid(),
            'ext' => 'pdf',
            'originalName' => 'report.pdf',
            'path' => '/tmp/report.pdf',
        ]);

        return $item;
    }

    // -------------------------------------------------------------------------
    // N-17: WhatsApp is switched off — publishing an acceptance that chose WhatsApp
    // texts the patient over SMS and creates no WhatsappMessage rows.
    // -------------------------------------------------------------------------

    public function test_publishing_a_whatsapp_acceptance_sends_sms_instead(): void
    {
        config(['services.omantel.api_url' => 'https://sms.test/send']);
        Http::fake(['sms.test/*' => Http::response('1')]);

        $acceptance = $this->createAcceptance([
            'whatsappNumber' => '91234567',
            'whatsapp' => true,
            'email' => false,
        ]);

        $this->addPublishedItem($acceptance);

        $publisher = User::factory()->create(['name' => 'Publisher N17']);

        $beforeCount = WhatsappMessage::count();

        /** @var AcceptanceService $service */
        $service = app(AcceptanceService::class);
        $service->publishAcceptance($acceptance, $publisher->id, silentlyPublish: false);

        $this->assertEquals($beforeCount, WhatsappMessage::count(), 'WhatsApp is switched off');
        Http::assertSent(fn ($request) => str_starts_with($request->url(), 'https://sms.test/send')
            && $request['MobileNo'] === '96891234567');
    }

    // -------------------------------------------------------------------------
    // N-18: publishAcceptance skips WhatsappMessage creation when no number set
    // -------------------------------------------------------------------------

    public function test_acceptance_service_skips_whatsapp_messages_when_no_number(): void
    {
        Notification::fake();

        // howReport without whatsappNumber
        $acceptance = $this->createAcceptance([
            'email' => false,
        ]);

        $this->addPublishedItem($acceptance);

        $publisher = User::factory()->create(['name' => 'Publisher N18']);

        $beforeCount = WhatsappMessage::count();

        /** @var AcceptanceService $service */
        $service = app(AcceptanceService::class);
        $service->publishAcceptance($acceptance, $publisher->id, silentlyPublish: false);

        $this->assertEquals($beforeCount, WhatsappMessage::count(), 'No WhatsappMessage should be created when whatsappNumber is absent');
    }
}
