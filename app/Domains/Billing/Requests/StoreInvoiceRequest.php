<?php

declare(strict_types=1);

namespace App\Domains\Billing\Requests;

use App\Domains\Billing\Models\Invoice;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class StoreInvoiceRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return Gate::allows("create", Invoice::class);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array|string>
     */
    public function rules(): array
    {
        return [
            // A project's acceptances are invoiced from the project page, never one by one.
            "acceptance_id" => ["required", Rule::exists("acceptances", "id")->whereNull("project_id")],
            "owner_id"      => "required",
            "owner_type"    => ["required", Rule::in(["patient", "referrer"])],
            "discount"      => "nullable|numeric|min:0",
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            "acceptance_id.exists" => "This acceptance is in a project. Generate its invoice from the project page.",
        ];
    }
}
