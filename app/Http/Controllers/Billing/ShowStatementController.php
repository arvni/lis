<?php

declare(strict_types=1);

namespace App\Http\Controllers\Billing;

use App\Domains\Billing\Models\Statement;
use App\Domains\Billing\Services\StatementService;
use App\Http\Controllers\Controller;
use Carbon\Carbon;
use Inertia\Inertia;
use Inertia\Response;

class ShowStatementController extends Controller
{
    public function __construct(private StatementService $statementService) {}

    public function __invoke(Statement $statement): Response
    {
        $this->authorize('view', $statement);

        $this->statementService->loadStatementForReport($statement);

        $invoices = $this->statementService->invoiceRows($statement->invoices);

        $totals = [
            'gross_amount' => collect($invoices)->sum('gross_amount'),
            'discounts'    => collect($invoices)->sum(fn($r) => $r['item_discounts'] + $r['invoice_discount']),
            'net_amount'   => collect($invoices)->sum('net_amount'),
        ];

        return Inertia::render('Statement/Show', [
            'statement' => [
                'id'            => $statement->id,
                'no'            => $statement->no,
                'issue_date'    => Carbon::parse($statement->issue_date)->format('M d, Y'),
                'customer_name' => $statement->referrer?->fullName,
                'total_samples' => $statement->invoices->sum('acceptances_count'),
                'generated_at'  => $statement->updated_at?->format('M d, Y H:i'),
            ],
            'invoices' => $invoices,
            'totals'   => $totals,
        ]);
    }
}
