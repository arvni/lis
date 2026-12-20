<?php

namespace App\Http\Controllers\Reception;

use App\Domains\Billing\Models\DiscountCard;
use App\Domains\Billing\Models\Payment;
use App\Domains\Reception\DTOs\AcceptanceDTO;
use App\Domains\Reception\Enums\AcceptanceStatus;
use App\Domains\Reception\Exceptions\AcceptanceNotDeletableException;
use App\Domains\Reception\Models\Acceptance;
use App\Domains\Reception\Models\Patient;
use App\Domains\Reception\Models\Sample;
use App\Domains\Reception\Notifications\WelcomeNotification;
use App\Domains\Reception\Requests\StoreAcceptanceRequest;
use App\Domains\Reception\Requests\UpdateAcceptanceRequest;
use App\Domains\Reception\Services\AcceptanceService;
use App\Domains\Setting\Repositories\SettingRepository;
use App\Http\Controllers\Controller;
use Exception;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class AcceptanceController extends Controller
{
    /**
     * Keys holding an amount, or the rule used to derive one.
     */
    private const MONEY_KEYS = [
        'price',
        'discount',
        'discounts',
        'price_type',
        'extra',
        'referrer_price',
        'referrer_price_type',
        'referrer_extra',
    ];

    public function __construct(private readonly AcceptanceService $acceptanceService,
        private readonly SettingRepository $settingRepository)
    {
        $this->middleware('indexProvider')->only('index');
    }

    /**
     * Display a listing of the resource.
     *
     * @throws AuthorizationException
     */
    public function index(Request $request): Response
    {
        $this->authorize('viewAny', Acceptance::class);
        $requestInputs = $request->all();

        $acceptances = $this->acceptanceService->listAcceptances($requestInputs);
        $acceptance = new Acceptance;

        return Inertia::render('Acceptance/Index',
            [
                'acceptances' => $acceptances,
                'requestInputs' => $requestInputs,
                'canView' => Gate::allows('view', Acceptance::class),
                'canUpdate' => Gate::allows('update', $acceptance),
                'canDelete' => Gate::allows('delete', $acceptance),
                'canCancel' => Gate::allows('cancel', $acceptance),
                'canEditInvoiced' => Gate::allows('editInvoiced', Acceptance::class),
                'canRestore' => Gate::allows('viewDeleted', Acceptance::class),
            ]);
    }

    /**
     * @throws AuthorizationException
     */
    public function create(Patient $patient, Request $request): RedirectResponse|Response
    {
        $this->authorize('create', Acceptance::class);
        $acceptance = $this->acceptanceService->getPendingAcceptance($patient);
        if ($acceptance) {
            return redirect()->route('acceptances.edit', $acceptance->id);
        }
        if ($request->session()->has('consultation')) {
            $acceptance = $this->acceptanceService->storeAcceptance(new AcceptanceDTO(
                $patient->id,
                2,
                $request->session()->get('consultation')->id,
                null,
                null,
                null,
                auth()->id(),
                null,
                null,
                null,
                null,
                [],
                AcceptanceStatus::PENDING,
            ));

            return redirect()->route('acceptances.edit', $acceptance);
        }
        $maxDiscount = $this->settingRepository->getSettingsByClassAndKey('Payment', 'maxDiscount');

        return Inertia::render('Acceptance/Add', ['patient' => $patient, 'maxDiscount' => $maxDiscount]);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(StoreAcceptanceRequest $acceptanceRequest, Patient $patient): RedirectResponse
    {
        $validatedData = $acceptanceRequest->validated();
        $acceptanceDto = new AcceptanceDTO(
            $patient->id,
            3,
            null,
            $acceptanceRequest->get('doctor')['id'] ?? null,
            null,
            $validatedData['referred'] ? $validatedData['referrer']['id'] : null,
            auth()->id(),
            $validatedData['referenceCode'] ?? null,
            $validatedData['samplerGender'] ?? null,
            $validatedData['howReport'] ?? [],
            $validatedData['doctor'] ?? null,
            $validatedData['acceptanceItems'] ?? [],
            AcceptanceStatus::PENDING,
            $validatedData['out_patient'] ?? false,
            projectId: isset($validatedData['project']['id']) ? (int) $validatedData['project']['id'] : null,
        );
        $acceptance = $this->acceptanceService->storeAcceptance($acceptanceDto);

        return redirect()->route('acceptances.edit', $acceptance->id)
            ->with(['success' => true, 'status' => 'Created Successfully']);
    }

    public function show(Acceptance $acceptance): Response
    {
        if ($acceptance->status == AcceptanceStatus::PENDING) {
            abort(403, 'This Acceptance Didnt Completely Registered Yet');
        }
        $acceptance = $this->acceptanceService->showAcceptance($acceptance);

        $canViewFinancials = Gate::allows('viewFinancials', $acceptance);
        $groupedItems = $this->acceptanceService->organizeAcceptanceItems($acceptance->acceptanceItems->toArray());
        $acceptanceItems = $acceptance->acceptanceItems->toArray();
        $invoice = $acceptance->invoice;

        // Hiding the amounts in the page alone would still ship them in the
        // Inertia payload, so they leave the server only for those allowed to see them.
        if (! $canViewFinancials) {
            $groupedItems = $this->withoutMoney($groupedItems);
            $acceptanceItems = $this->withoutMoney($acceptanceItems);
            $invoice = null;
        }

        $data = [
            'acceptance' => array_merge(Arr::except($acceptance->toArray(), [
                'acceptance_items',
                'invoice',
                'payments',
                'prescription',
                'patient',
                // Sent once, shaped, as `related` below.
                'samples',
                'referrer_orders',

            ]),
                ([
                    'acceptance_items' => $groupedItems,
                    'prescription' => $acceptance->prescription ? [
                        'id' => $acceptance->prescription->hash,
                        'originalName' => $acceptance->prescription->originalName,
                    ] : null,
                ])),
            'patient' => $acceptance->patient,
            'acceptanceItems' => $acceptanceItems,
            'invoice' => $invoice,
            // This was a value with no key, so the prop never reached the page and
            // the receipt button fell back to a 0% threshold.
            'minAllowablePayment' => $this->settingRepository->getSettingsByClassAndKey('Payment', 'minPayment'),
            'canEdit' => Gate::allows('update', $acceptance),
            'canPrintBarcode' => $acceptance->status === AcceptanceStatus::PROCESSING || $acceptance->status === AcceptanceStatus::REPORTED || $acceptance->status === AcceptanceStatus::WAITING_FOR_ENTERING || $acceptance->status === AcceptanceStatus::POOLING,
            'canCheckStatus' => Gate::allows('checkStatus', $acceptance),
            'canSyncWithProvider' => Gate::allows('syncWithProvider', $acceptance),
            'canResendReportMessage' => Gate::allows('resendReportMessage', $acceptance),
            'canUpdatePriority' => Gate::allows('Reception.Acceptances.Update Priority'),
            // Editing prices you are not allowed to see makes no sense, so the
            // editor is offered only alongside the amounts themselves. The
            // endpoint's own authorization is unchanged.
            'canEditItemPrices' => $canViewFinancials && Gate::allows('editItemPrices', $acceptance),
            'canViewFinancials' => $canViewFinancials,
            // Seeing the money and taking a payment are separate concerns: a
            // cashier takes payments, a technician may only look.
            'canCreatePayment' => $canViewFinancials && Gate::allows('create', Payment::class),
            'maxDiscount' => $this->settingRepository->getSettingsByClassAndKey('Payment', 'maxDiscount'),
            'discountCard' => $this->discountCardSummary($acceptance),
            'canApplyDiscountCard' => Gate::allows('apply', DiscountCard::class),
            'related' => $this->relatedRecords($acceptance, $invoice),
        ];

        return Inertia::render('Acceptance/Show', $data);
    }

    /**
     * Strip every amount out of an items payload.
     *
     * Money sits in several shapes inside the tree — on each item, summed onto
     * its panel, and again on the catalogue entry the item points at — so the
     * keys are removed wherever they appear rather than at known paths. The
     * payload is normalised through JSON first because the tree mixes arrays,
     * objects and collections.
     */
    private function withoutMoney(mixed $items): mixed
    {
        return $this->stripMoneyKeys(json_decode((string) json_encode($items), true));
    }

    private function stripMoneyKeys(mixed $data): mixed
    {
        if (! is_array($data)) {
            return $data;
        }

        $stripped = [];
        foreach ($data as $key => $value) {
            if (is_string($key) && in_array($key, self::MONEY_KEYS, true)) {
                continue;
            }
            $stripped[$key] = $this->stripMoneyKeys($value);
        }

        return $stripped;
    }

    /**
     * Links from the acceptance page to its invoice, referrer, referrer orders and samples. Each
     * link is offered only to users the target page's own permission lets in, so it never 403s.
     *
     * @param  mixed  $invoice  the invoice the page may show (null without financial access)
     * @return array<string, mixed>
     */
    private function relatedRecords(Acceptance $acceptance, mixed $invoice): array
    {
        $samples = $acceptance->samples->unique('id')->values();

        return [
            'invoiceId' => $invoice && Gate::allows('view', $invoice) ? $invoice->id : null,
            'referrerId' => $acceptance->referrer && Gate::allows('view', $acceptance->referrer)
                ? $acceptance->referrer->id
                : null,
            'project' => $acceptance->project ? [
                'id' => $acceptance->project->id,
                'name' => $acceptance->project->name,
                'canView' => Gate::allows('view', $acceptance->project),
            ] : null,
            'referrerOrders' => $acceptance->referrerOrders
                ->filter(fn ($order) => Gate::allows('view', $order))
                ->map(fn ($order) => [
                    'id' => $order->id,
                    'order_id' => $order->order_id,
                    'status' => $order->status,
                ])->values(),
            'samples' => $samples->map(fn (Sample $sample) => [
                'id' => $sample->id,
                'barcode' => $sample->barcode,
                'status' => $sample->status,
                'sample_type' => $sample->sampleType?->name,
                'collection_date' => $sample->collection_date,
                'received_at' => $sample->received_at,
            ]),
            'canListSamples' => Gate::allows('viewAny', Sample::class),
        ];
    }

    /**
     * The attached partner card, as much of it as reception needs to see.
     *
     * @return array<string, mixed>|null
     */
    private function discountCardSummary(Acceptance $acceptance): ?array
    {
        $acceptance->loadMissing('discountCard.partner:id,name');
        $card = $acceptance->discountCard;

        if (! $card) {
            return null;
        }

        return [
            'id' => $card->id,
            'number' => $card->number,
            'partner' => $card->partner?->name,
            'expires_at' => $card->expires_at?->format('Y-m-d'),
        ];
    }

    /**
     * edit a created resource in storage.
     *
     * @throws AuthorizationException
     */
    public function edit(Acceptance $acceptance, Request $request): Response
    {
        $this->authorize('update', $acceptance);
        // Get acceptance data with organized items from service
        $acceptanceData = $this->acceptanceService->prepareAcceptanceForEdit($acceptance);
        $maxDiscount = $this->settingRepository->getSettingsByClassAndKey('Payment', 'maxDiscount');

        return Inertia::render('Acceptance/Edit', [
            'acceptance' => $acceptanceData,
            'maxDiscount' => $maxDiscount,
        ]);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Acceptance $acceptance, UpdateAcceptanceRequest $request): RedirectResponse
    {
        $this->authorize('update', $acceptance);
        $status = $acceptance->status;
        // Get validated data
        $validatedData = $request->validated();
        // Get current step
        $currentStep = $validatedData['step'] ?? 5;

        // Check if this is a final submission
        $isFinalStep = (int) $currentStep >= 5;
        try {
            // Update the acceptance
            $updatedAcceptance = $this->acceptanceService->updateAcceptance($acceptance, $validatedData);
            // If this is the final step, update status to "completed"
            if ($isFinalStep) {
                if ($status == AcceptanceStatus::PENDING) {
                    // Welcome SMS to the patient's phone (WhatsApp is switched off and texted instead).
                    $updatedAcceptance->loadMissing('patient', 'reportDate');
                    if ($updatedAcceptance->notifiesPatientBySms() && $updatedAcceptance->patient?->phone) {
                        $updatedAcceptance->patient->notify(new WelcomeNotification($updatedAcceptance, $updatedAcceptance->reportDate?->report_date));
                    }
                    if (isset($updatedAcceptance->howReport['sendToReferrer']) && ($updatedAcceptance->howReport['sendToReferrer'])) {
                        $updatedAcceptance->loadMissing('referrer', 'reportDate');
                        $updatedAcceptance->referrer->notify(new WelcomeNotification($updatedAcceptance, $updatedAcceptance->reportDate?->report_date));
                    }
                }

                // Redirect to the acceptance details page with success message
                return redirect()
                    ->route('acceptances.show', $updatedAcceptance)
                    ->with(['success' => true, 'status' => 'Acceptance successfully updated and finalized.']);
            }
            if ($updatedAcceptance->status !== AcceptanceStatus::PENDING) {
                return redirect()->route('acceptances.show', $updatedAcceptance->id)
                    ->with('info', 'Progress saved successfully.');
            }

            // For intermediate steps, return to the edit page
            return redirect()->route('acceptances.edit', $updatedAcceptance->id)
                ->with('info', 'Progress saved successfully.');

        } catch (Exception $e) {
            // Handle any exceptions
            return redirect()->back()
                ->withInput()
                ->withErrors('An error occurred: '.$e->getMessage());
        }
    }

    /**
     * Remove the specified resource from storage.
     *
     * @throws AuthorizationException
     */
    public function destroy(Acceptance $acceptance): RedirectResponse
    {
        $this->authorize('delete', $acceptance);
        $title = $acceptance->patient?->fullName ?: "Acceptance #{$acceptance->id}";
        try {
            $this->acceptanceService->deleteAcceptance($acceptance);
        } catch (AcceptanceNotDeletableException $e) {
            // The delete action is hidden for these statuses, but a stale list or a
            // status change mid-session can still get here — answer with an error the
            // page can render instead of a 500.
            return back()->withErrors(['message' => $e->getMessage()]);
        }

        return back()->with(['success' => true, 'status' => "$title Successfully Deleted."]);
    }
}
