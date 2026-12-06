<?php

declare(strict_types=1);

namespace App\Domains\Inventory\Requests;

use App\Domains\Inventory\Models\StockTransaction;

class UpdateStockTransactionRequest extends StoreStockTransactionRequest
{
    /**
     * Checked before validation, so someone without the clearance learns
     * nothing about the form. Approved transactions need the higher one.
     */
    public function authorize(): bool
    {
        $transaction = $this->route('transaction');
        $ability = $transaction instanceof StockTransaction && $transaction->isApproved() ? 'editApproved' : 'create';

        return (bool) $this->user()?->can($ability, StockTransaction::class);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $rules = parent::rules();
        unset($rules['transaction_type']);

        // Lines keep their id so an approved edit can find the lots they opened.
        $rules['lines.*.id'] = 'nullable|integer';

        // Changing booked stock has to say why; it goes on the audit trail.
        $transaction = $this->route('transaction');
        $rules['edit_reason'] = $transaction instanceof StockTransaction && $transaction->isApproved()
            ? 'required|string|max:1000'
            : 'nullable|string|max:1000';

        return $rules;
    }
}
