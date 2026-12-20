<?php

declare(strict_types=1);

namespace App\Http\Controllers\Reception;

use App\Domains\Reception\Models\WorkingDayException;
use App\Domains\Reception\Requests\StoreWorkingDayExceptionRequest;
use App\Domains\Reception\Services\WorkingCalendarService;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;

class WorkingDayExceptionController extends Controller
{
    public function __construct(private readonly WorkingCalendarService $calendarService) {}

    public function store(StoreWorkingDayExceptionRequest $request): RedirectResponse
    {
        $title = (string) $request->validated('title');
        $this->calendarService->saveExceptions(
            $request->from(),
            $request->to(),
            $request->boolean('is_working'),
            $title,
        );

        return back()->with(['success' => true, 'status' => "$title added to the working calendar"]);
    }

    public function destroy(WorkingDayException $workingDayException): RedirectResponse
    {
        Gate::authorize('Reception.TAT.Manage Working Days');

        $title = $workingDayException->title;
        $this->calendarService->deleteException($workingDayException);

        return back()->with(['success' => true, 'status' => "$title removed from the working calendar"]);
    }
}
