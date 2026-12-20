<?php

declare(strict_types=1);


namespace App\Domains\Billing\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class InvoiceAcceptanceUpdateEvent
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    /**
     * @param  bool  $recompose  build the invoice lines right away; false when several acceptances
     *                           are attached one after another and the caller builds them once
     */
    public function __construct(
        public int $acceptanceId,
        public int $invoiceId,
        public bool $recompose = true,
    ) {
    }
}
