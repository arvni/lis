<?php

namespace App\Domains\Reception\Policies;

use App\Domains\Reception\Enums\AcceptanceStatus;
use App\Domains\Reception\Models\Acceptance;
use App\Domains\User\Models\User;

class AcceptancePolicy
{
    /**
     * Determine whether the user can view any models.
     */
    public function viewAny(User $authUser): bool
    {
        return $authUser->can('Reception.Acceptances.List Acceptance');
    }

    /**
     * Determine whether the user can create models.
     */
    public function create(User $authUser): bool
    {
        return $authUser->can('Reception.Acceptances.Create Acceptance');
    }

    /**
     * Determine whether the user can view the model.
     */
    public function view(User $user): bool
    {
        return $user->can('Reception.Acceptances.View Acceptance');
    }

    /**
     * Determine whether the user can update the model.
     */
    public function update(User $authUser, Acceptance $acceptance): bool
    {
        $allowed = $authUser->can('Reception.Acceptances.Edit Acceptance') || $acceptance->status == AcceptanceStatus::PENDING;
        if (! $allowed) {
            return false;
        }
        if ($acceptance->invoice_id) {
            return $authUser->can('Reception.Acceptances.Edit Invoiced Acceptance');
        }

        return true;
    }

    public function cancel(User $authUser, Acceptance $acceptance): bool
    {
        $allowed = $authUser->can('Reception.Acceptances.Cancel Acceptance');
        if (! $allowed) {
            return false;
        }
        if ($acceptance->invoice_id) {
            return $authUser->can('Reception.Acceptances.Edit Invoiced Acceptance');
        }

        return true;
    }

    public function delete(User $authUser, Acceptance $acceptance): bool
    {
        $allowed = $authUser->can('Reception.Acceptances.Delete Acceptance') || $acceptance->status == AcceptanceStatus::PENDING;
        if (! $allowed) {
            return false;
        }
        if ($acceptance->invoice_id) {
            return $authUser->can('Reception.Acceptances.Edit Invoiced Acceptance');
        }

        return true;
    }

    /**
     * Deleted acceptances are a recovery tool, not part of the daily list, so
     * seeing them and restoring them ride on the same dedicated permission.
     */
    public function viewDeleted(User $authUser): bool
    {
        return $authUser->can('Reception.Acceptances.Restore Acceptance');
    }

    public function restore(User $authUser, Acceptance $acceptance): bool
    {
        return $authUser->can('Reception.Acceptances.Restore Acceptance');
    }

    public function editInvoiced(User $authUser): bool
    {
        return $authUser->can('Reception.Acceptances.Edit Invoiced Acceptance');
    }

    /**
     * Determine whether the user can edit the price and discount of an
     * acceptance's items. This is only allowed before an invoice has been
     * created for the acceptance.
     */
    public function editItemPrices(User $authUser, Acceptance $acceptance): bool
    {
        if ($acceptance->invoice_id) {
            return false;
        }
        // Changing an amount you are not allowed to see would be a blind write,
        // so editing prices requires being able to read them first.
        if (! $this->viewFinancials($authUser, $acceptance)) {
            return false;
        }

        return $authUser->can('Reception.Acceptances.Edit Item Prices');
    }

    /**
     * Determine whether the user can see what an acceptance costs — the item
     * prices and discounts, the invoice, and the payments against it. Reception
     * staff who only register patients do not need to see the money.
     */
    public function viewFinancials(User $authUser, Acceptance $acceptance): bool
    {
        return $authUser->can('Reception.Financials.View');
    }

    public function sampleCollection(User $authUser): bool
    {
        return $authUser->can('Sample Collection');
    }

    /**
     * Determine whether the user can view financial check page.
     */
    public function financialCheck(User $authUser): bool
    {
        return $authUser->can('Report.Financial Check');
    }

    /**
     * Determine whether the user can approve financial for the acceptance.
     */
    public function approveFinancial(User $authUser, Acceptance $acceptance): bool
    {
        return $authUser->can('Report.Approve Financial');
    }

    /**
     * Determine whether the user can check and update acceptance status.
     */
    public function checkStatus(User $authUser, Acceptance $acceptance): bool
    {
        return $authUser->can('Reception.Acceptances.Check Status');
    }

    /**
     * Re-send a referred acceptance to its provider. Only an acceptance with a
     * referrer and at least one reportable item has anything to send.
     */
    public function syncWithProvider(User $authUser, Acceptance $acceptance): bool
    {
        if (! $authUser->can('Reception.Acceptances.Sync With Provider')) {
            return false;
        }

        return $acceptance->referrer_id !== null
            && $acceptance->acceptanceItems()->where('reportless', false)->exists();
    }

    /**
     * Send the patient the "your report is ready" message again. Only a reported acceptance with
     * at least one reportable item has a report to tell the patient about.
     */
    public function resendReportMessage(User $authUser, Acceptance $acceptance): bool
    {
        if (! $authUser->can('Reception.Acceptances.Resend Report Message')) {
            return false;
        }

        return $acceptance->status === AcceptanceStatus::REPORTED
            && $acceptance->acceptanceItems()->where('reportless', false)->exists();
    }
}
