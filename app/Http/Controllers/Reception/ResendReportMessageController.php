<?php

declare(strict_types=1);

namespace App\Http\Controllers\Reception;

use App\Domains\Reception\Models\Acceptance;
use App\Domains\Reception\Services\AcceptanceService;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Log;

/**
 * Sends the patient of a reported acceptance the "your report is ready" message again, the same
 * message publishing sends (SMS to the patient's phone).
 */
class ResendReportMessageController extends Controller
{
    private const SKIP_REASONS = [
        'no_patient' => 'This acceptance has no patient, so there is no one to send to.',
        'no_sms' => 'SMS was not chosen in "How to Notify" for this acceptance, so no message is sent.',
        'no_phone' => 'The patient has no phone number. Add one to the patient, then resend.',
    ];

    public function __construct(private readonly AcceptanceService $acceptanceService) {}

    public function __invoke(Acceptance $acceptance): RedirectResponse
    {
        $this->authorize('resendReportMessage', $acceptance);

        $result = $this->acceptanceService->resendReportMessage($acceptance);

        if (! $result['sent']) {
            return back()->withErrors([
                'resend' => self::SKIP_REASONS[$result['reason'] ?? ''] ?? 'No message was sent.',
            ]);
        }

        Log::info('Report message resent', ['acceptance_id' => $acceptance->id, 'user_id' => auth()->id()]);

        return back()->with(['success' => true, 'status' => 'The report message is being sent to the patient again.']);
    }
}
