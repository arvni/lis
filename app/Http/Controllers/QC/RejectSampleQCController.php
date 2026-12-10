<?php

declare(strict_types=1);

namespace App\Http\Controllers\QC;

use App\Domains\Reception\Models\Sample;
use App\Domains\Reception\Services\AcceptanceItemService;
use App\Domains\Reception\Services\SampleQcService;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class RejectSampleQCController extends Controller
{
    public function __invoke(Request $request, Sample $sample, AcceptanceItemService $acceptanceItemService, SampleQcService $sampleQcService): RedirectResponse
    {
        Gate::authorize('QC.Samples.Approve Sample');
        // Only users who may open a section this sample goes to (see SampleQcService).
        abort_unless($sampleQcService->canReview($sample), 403, 'This sample goes to a section you cannot open.');

        if ($sample->qc_status !== 'pending') {
            return redirect()->back()->with('status', 'Sample is not pending QC.');
        }

        $request->validate(['rejection_reason' => 'required|string|max:1000']);

        $sample->load('activeAcceptanceItems');

        foreach ($sample->activeAcceptanceItems as $acceptanceItem) {
            $acceptanceItemService->rejectSample($acceptanceItem, $sample->id);
        }

        $sample->update([
            'qc_status' => 'rejected',
            'qc_approved_by_id' => auth()->id(),
            'qc_approved_at' => now(),
            'rejection_reason' => $request->rejection_reason,
        ]);

        return redirect()->back()->with(['success' => true, 'status' => 'Sample QC rejected.']);
    }
}
