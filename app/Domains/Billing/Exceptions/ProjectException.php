<?php

declare(strict_types=1);

namespace App\Domains\Billing\Exceptions;

use DomainException;
use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * A project rule refused the change. The message is written for the user, so it is shown to them
 * as a form error instead of a server error page.
 */
class ProjectException extends DomainException implements ShouldntReport
{
    public function render(Request $request): JsonResponse|RedirectResponse
    {
        if ($request->expectsJson()) {
            return response()->json(['message' => $this->getMessage()], 422);
        }

        return back()->withErrors(['message' => $this->getMessage()]);
    }
}
