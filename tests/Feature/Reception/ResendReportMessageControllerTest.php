<?php

declare(strict_types=1);

namespace Tests\Feature\Reception;

use App\Domains\Laboratory\Enums\TestType;
use App\Domains\Laboratory\Models\Method;
use App\Domains\Laboratory\Models\MethodTest;
use App\Domains\Laboratory\Models\Test;
use App\Domains\Reception\Enums\AcceptanceStatus;
use App\Domains\Reception\Models\Acceptance;
use App\Domains\Reception\Models\AcceptanceItem;
use App\Domains\Reception\Models\Patient;
use App\Domains\Reception\Notifications\PatientReportPublished;
use App\Domains\User\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * The acceptance page's "Resend Report SMS" button: offered only for a reported acceptance with a
 * reportable item, to users with its own permission, and it sends the report-ready message again.
 */
class ResendReportMessageControllerTest extends TestCase
{
    use RefreshDatabase;

    private const PERMISSION = 'Reception.Acceptances.Resend Report Message';

    private Patient $patient;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Notification::fake();

        $this->actingAs($this->userWithPermission());

        $this->patient = Patient::create([
            'fullName' => 'Resend Patient',
            'idNo' => 'RSN'.Str::random(6),
            'nationality' => 'OM',
            'dateOfBirth' => '1990-01-01',
            'gender' => 'female',
            'phone' => '91234567',
            'registrar_id' => auth()->id(),
        ]);
    }

    public function test_a_reported_acceptance_sends_the_report_message_again(): void
    {
        $acceptance = $this->createAcceptance(AcceptanceStatus::REPORTED, ['sms' => true]);
        $this->createItem($acceptance, reportless: false);

        $this->get(route('acceptances.show', $acceptance))
            ->assertInertia(fn ($page) => $page->where('canResendReportMessage', true));

        $this->post(route('acceptances.resendReportMessage', $acceptance))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', 'The report message is being sent to the patient again.');

        Notification::assertSentTo($this->patient, PatientReportPublished::class,
            fn (PatientReportPublished $n) => $n->acceptance->is($acceptance));
    }

    public function test_an_old_whatsapp_choice_is_resent_as_sms(): void
    {
        $acceptance = $this->createAcceptance(AcceptanceStatus::REPORTED, ['whatsapp' => true]);
        $this->createItem($acceptance, reportless: false);

        $this->post(route('acceptances.resendReportMessage', $acceptance))->assertSessionHasNoErrors();

        Notification::assertSentTo($this->patient, PatientReportPublished::class);
    }

    public function test_it_says_why_when_nothing_is_sent(): void
    {
        $printOnly = $this->createAcceptance(AcceptanceStatus::REPORTED, ['print' => true]);
        $this->createItem($printOnly, reportless: false);

        $this->post(route('acceptances.resendReportMessage', $printOnly))
            ->assertSessionHasErrors(['resend' => 'SMS was not chosen in "How to Notify" for this acceptance, so no message is sent.']);

        $this->patient->update(['phone' => null]);
        $noPhone = $this->createAcceptance(AcceptanceStatus::REPORTED, ['sms' => true]);
        $this->createItem($noPhone, reportless: false);

        $this->post(route('acceptances.resendReportMessage', $noPhone))
            ->assertSessionHasErrors(['resend' => 'The patient has no phone number. Add one to the patient, then resend.']);

        Notification::assertNothingSent();
    }

    public function test_only_a_reported_acceptance_with_a_reportable_item_can_resend(): void
    {
        $notReported = $this->createAcceptance(AcceptanceStatus::PROCESSING, ['sms' => true]);
        $this->createItem($notReported, reportless: false);

        $onlyReportless = $this->createAcceptance(AcceptanceStatus::REPORTED, ['sms' => true]);
        $this->createItem($onlyReportless, reportless: true);

        $this->post(route('acceptances.resendReportMessage', $notReported))->assertForbidden();
        $this->post(route('acceptances.resendReportMessage', $onlyReportless))->assertForbidden();
        Notification::assertNothingSent();

        $this->get(route('acceptances.show', $notReported))
            ->assertInertia(fn ($page) => $page->where('canResendReportMessage', false));
        $this->get(route('acceptances.show', $onlyReportless))
            ->assertInertia(fn ($page) => $page->where('canResendReportMessage', false));
    }

    public function test_it_needs_the_permission(): void
    {
        $acceptance = $this->createAcceptance(AcceptanceStatus::REPORTED, ['sms' => true]);
        $this->createItem($acceptance, reportless: false);

        $this->actingAs(User::factory()->create())
            ->post(route('acceptances.resendReportMessage', $acceptance))
            ->assertForbidden();
        Notification::assertNothingSent();
    }

    private function userWithPermission(): User
    {
        $user = User::factory()->create();
        foreach ([self::PERMISSION, 'Reception.Acceptances.View Acceptance'] as $permission) {
            Permission::findOrCreate($permission);
            $user->givePermissionTo($permission);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $user;
    }

    /** @param array<string, bool> $howReport */
    private function createAcceptance(AcceptanceStatus $status, array $howReport): Acceptance
    {
        return Acceptance::create([
            'status' => $status,
            'step' => 5,
            'patient_id' => $this->patient->id,
            'acceptor_id' => auth()->id(),
            'howReport' => $howReport,
            'financial_approved' => false,
            'out_patient' => false,
            'waiting_for_pooling' => false,
        ]);
    }

    private function createItem(Acceptance $acceptance, bool $reportless): AcceptanceItem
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
        ]);
        $methodTest = MethodTest::create([
            'method_id' => $method->id,
            'test_id' => $test->id,
            'is_default' => true,
            'status' => true,
        ]);

        return AcceptanceItem::create([
            'acceptance_id' => $acceptance->id,
            'method_test_id' => $methodTest->id,
            'price' => 10,
            'discount' => 0,
            'reportless' => $reportless,
            'sampleless' => $reportless,
            'no_sample' => 1,
            'customParameters' => [],
            'timeline' => [],
        ]);
    }
}
