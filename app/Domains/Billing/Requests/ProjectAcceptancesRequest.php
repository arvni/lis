<?php

declare(strict_types=1);

namespace App\Domains\Billing\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** The acceptances picked on the project page. Who may act on them depends on the action, so the controller asks. */
class ProjectAcceptancesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'acceptance_ids' => ['required', 'array', 'min:1', 'max:1000'],
            'acceptance_ids.*' => ['integer', 'distinct', Rule::exists('acceptances', 'id')->withoutTrashed()],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['acceptance_ids.required' => 'Please select at least one acceptance.'];
    }

    /** @return list<int> */
    public function acceptanceIds(): array
    {
        return array_values(array_map('intval', $this->validated('acceptance_ids')));
    }
}
