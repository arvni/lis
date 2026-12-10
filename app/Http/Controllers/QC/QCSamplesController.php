<?php

declare(strict_types=1);

namespace App\Http\Controllers\QC;

use App\Domains\Reception\Services\SampleQcService;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Samples waiting for QC, limited to the sections the user may open (see SampleQcService).
 */
class QCSamplesController extends Controller
{
    public function __construct(private readonly SampleQcService $sampleQcService) {}

    public function __invoke(Request $request): Response
    {
        Gate::authorize('QC.Samples.List Samples');

        $validated = $request->validate([
            'section_id' => ['nullable', 'integer'],
            'search' => ['nullable', 'string', 'max:100'],
            'sample_type_id' => ['nullable', 'integer'],
            'collected_from' => ['nullable', 'date'],
            'collected_to' => ['nullable', 'date', 'after_or_equal:collected_from'],
        ]);
        $filters = [
            'section_id' => isset($validated['section_id']) ? (int) $validated['section_id'] : null,
            'search' => isset($validated['search']) ? trim((string) $validated['search']) : null,
            'sample_type_id' => isset($validated['sample_type_id']) ? (int) $validated['sample_type_id'] : null,
            'collected_from' => $validated['collected_from'] ?? null,
            'collected_to' => $validated['collected_to'] ?? null,
        ];

        $result = $this->sampleQcService->listPending($filters);

        return Inertia::render('QC/Samples/Index', [
            'samples' => $result['samples'],
            'sections' => $result['sections'],
            'sampleTypes' => $result['sampleTypes'],
            'filters' => $filters,
        ]);
    }
}
