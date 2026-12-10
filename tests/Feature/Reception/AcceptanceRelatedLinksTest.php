<?php

declare(strict_types=1);

namespace Tests\Feature\Reception;

use App\Domains\Billing\Enums\InvoiceStatus;
use App\Domains\Billing\Models\Invoice;
use App\Domains\Laboratory\Enums\TestType;
use App\Domains\Laboratory\Models\Method;
use App\Domains\Laboratory\Models\MethodTest;
use App\Domains\Laboratory\Models\SampleType;
use App\Domains\Laboratory\Models\Test;
use App\Domains\Reception\Enums\AcceptanceStatus;
use App\Domains\Reception\Models\Acceptance;
use App\Domains\Reception\Models\AcceptanceItem;
use App\Domains\Reception\Models\Patient;
use App\Domains\Reception\Models\Sample;
use App\Domains\Referrer\Models\Referrer;
use App\Domains\Referrer\Models\ReferrerOrder;
use App\Domains\User\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * The acceptance page links to its invoice, referrer, referrer orders and samples. Each link rides
 * on the target page's existing permission, so it is offered only to users that page lets in.
 */
class AcceptanceRelatedLinksTest extends TestCase
{
    use RefreshDatabase;

    private const VIEW = 'Reception.Acceptances.View Acceptance';

    private const ALL = [
        self::VIEW,
        'Reception.Financials.View',
        'Billing.Invoices.View Invoice',
        'Referrer.View Referrer',
        'Referrer.Referrer Orders.View Referrer Order',
        'Sample Collection.Samples.List Samples',
    ];

    private Acceptance $acceptance;

    private Invoice $invoice;

    private Referrer $referrer;

    private ReferrerOrder $order;

    private Sample $sample;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        $registrar = User::factory()->create();
        $patient = Patient::create([
            'fullName' => 'Linked Patient',
            'idNo' => 'LNK'.Str::random(6),
            'nationality' => 'OM',
            'dateOfBirth' => '1990-01-01',
            'gender' => 'male',
            'registrar_id' => $registrar->id,
        ]);
        $this->referrer = Referrer::create([
            'fullName' => 'Linked Referrer',
            'email' => 'linked'.uniqid().'@example.com',
            'phoneNo' => '90000000',
            'billingInfo' => [],
        ]);
        $this->invoice = Invoice::create([
            'user_id' => $registrar->id,
            'owner_id' => $patient->id,
            'owner_type' => 'patient',
            'status' => InvoiceStatus::WAITING_FOR_PAYMENT->value,
            'discount' => 0,
        ]);
        $this->acceptance = Acceptance::create([
            'status' => AcceptanceStatus::PROCESSING,
            'step' => 5,
            'patient_id' => $patient->id,
            'acceptor_id' => $registrar->id,
            'referrer_id' => $this->referrer->id,
            'invoice_id' => $this->invoice->id,
            'financial_approved' => false,
            'out_patient' => false,
            'waiting_for_pooling' => false,
        ]);
        $this->order = ReferrerOrder::create([
            'acceptance_id' => $this->acceptance->id,
            'referrer_id' => $this->referrer->id,
            'order_id' => 'ORD-LINK',
            'orderInformation' => [],
            'status' => 'processing',
            'patient_id' => $patient->id,
        ]);

        $item = $this->createItem();
        $sampleType = SampleType::create(['name' => 'Blood Link', 'orderable' => true, 'required_barcode' => false]);
        $this->sample = Sample::create([
            'barcode' => 'BC-LINK',
            'patient_id' => $patient->id,
            'sample_type_id' => $sampleType->id,
            'sampler_id' => $registrar->id,
        ]);
        $item->samples()->attach($this->sample->id, ['active' => true]);
    }

    public function test_a_user_with_the_permissions_gets_every_link_and_the_samples(): void
    {
        $this->actingAs($this->userWith(self::ALL))
            ->get(route('acceptances.show', $this->acceptance))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('related.invoiceId', $this->invoice->id)
                ->where('related.referrerId', $this->referrer->id)
                ->where('related.referrerOrders.0.id', $this->order->id)
                ->where('related.referrerOrders.0.order_id', 'ORD-LINK')
                ->where('related.samples.0.barcode', 'BC-LINK')
                ->where('related.samples.0.sample_type', 'Blood Link')
                ->where('related.canListSamples', true)
                ->missing('acceptance.samples')
                ->missing('acceptance.referrer_orders'));
    }

    public function test_without_the_permissions_there_are_no_links_but_the_samples_still_show(): void
    {
        $this->actingAs($this->userWith([self::VIEW]))
            ->get(route('acceptances.show', $this->acceptance))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('related.invoiceId', null)
                ->where('related.referrerId', null)
                ->where('related.referrerOrders', [])
                ->where('related.canListSamples', false)
                ->where('related.samples.0.barcode', 'BC-LINK'));
    }

    public function test_the_invoice_link_also_needs_financial_access(): void
    {
        // May open invoices, but not see this acceptance's money: the page has no invoice to link.
        $this->actingAs($this->userWith([self::VIEW, 'Billing.Invoices.View Invoice']))
            ->get(route('acceptances.show', $this->acceptance))
            ->assertInertia(fn (Assert $page) => $page->where('related.invoiceId', null));
    }

    /** @param list<string> $permissions */
    private function userWith(array $permissions): User
    {
        $user = User::factory()->create();
        foreach ($permissions as $permission) {
            Permission::findOrCreate($permission);
            $user->givePermissionTo($permission);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $user;
    }

    private function createItem(): AcceptanceItem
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
    }
}
