<?php

declare(strict_types=1);

namespace App\Domains\Reception\Requests;

use Carbon\Carbon;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class StoreWorkingDayExceptionRequest extends FormRequest
{
    /** Each date of the range is stored on its own, so a mistyped year must not create thousands. */
    private const MAX_DAYS = 60;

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
            'title' => ['required', 'string', 'max:255'],
            'is_working' => ['required', 'boolean'],
            'date_from' => ['bail', 'required', 'date_format:Y-m-d'],
            'date_to' => [
                'bail', 'nullable', 'date_format:Y-m-d', 'after_or_equal:date_from',
                function (string $attribute, mixed $value, Closure $fail): void {
                    $from = strtotime((string) $this->input('date_from'));
                    if ($from !== false && strtotime((string) $value) - $from >= self::MAX_DAYS * 86400) {
                        $fail('Add at most '.self::MAX_DAYS.' days at a time.');
                    }
                },
            ],
        ];
    }

    public function from(): Carbon
    {
        return Carbon::parse($this->validated('date_from'));
    }

    public function to(): Carbon
    {
        return Carbon::parse($this->validated('date_to') ?? $this->validated('date_from'));
    }
}
