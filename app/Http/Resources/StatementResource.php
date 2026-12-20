<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin \App\Domains\Billing\Models\Statement
 */
class StatementResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            ... parent::toArray($request),
            // A project's invoice comes up once per acceptance on it.
            "invoices" => $this->acceptances->map(fn($item) => $item->invoice)->unique("id")->values(),
            "referrer" => ["id" => $this->referrer_id, "name" => $this->referrer?->fullName]
        ];
    }
}
