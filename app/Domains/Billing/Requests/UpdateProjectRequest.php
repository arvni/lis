<?php

declare(strict_types=1);

namespace App\Domains\Billing\Requests;

use Illuminate\Support\Facades\Gate;

class UpdateProjectRequest extends StoreProjectRequest
{
    public function authorize(): bool
    {
        return Gate::allows('update', $this->route('project'));
    }
}
