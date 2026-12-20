<?php

declare(strict_types=1);

namespace App\Http\Controllers\Reception;

use App\Domains\Reception\Requests\UpdateWorkingWeekdaysRequest;
use App\Domains\Reception\Services\WorkingCalendarService;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;

class UpdateWorkingWeekdaysController extends Controller
{
    public function __construct(private readonly WorkingCalendarService $calendarService) {}

    public function __invoke(UpdateWorkingWeekdaysRequest $request): RedirectResponse
    {
        $this->calendarService->updateWeekdays($request->weekdays());

        return back()->with(['success' => true, 'status' => 'Working week updated successfully']);
    }
}
