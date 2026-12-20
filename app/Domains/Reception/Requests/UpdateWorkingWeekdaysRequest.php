<?php

declare(strict_types=1);

namespace App\Domains\Reception\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class UpdateWorkingWeekdaysRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('Reception.TAT.Manage Working Days');
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'weekdays' => ['required', 'array', 'min:1'],
            'weekdays.*' => ['integer', 'between:0,6', 'distinct'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['weekdays.required' => 'Select at least one working day.'];
    }

    /**
     * @return list<int>
     */
    public function weekdays(): array
    {
        return array_values(array_map(intval(...), $this->validated('weekdays')));
    }
}
