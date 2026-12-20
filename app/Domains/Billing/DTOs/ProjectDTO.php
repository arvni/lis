<?php

declare(strict_types=1);

namespace App\Domains\Billing\DTOs;

class ProjectDTO
{
    public function __construct(
        public string $name,
        public int $referrerId,
        public ?string $referenceNo = null,
        public ?string $notes = null,
    ) {}

    /** @param  array<string, mixed>  $data  validated request data */
    public static function fromArray(array $data): self
    {
        return new self(
            $data['name'],
            (int) $data['referrer_id'],
            $data['reference_no'] ?? null,
            $data['notes'] ?? null,
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'referrer_id' => $this->referrerId,
            'reference_no' => $this->referenceNo,
            'notes' => $this->notes,
        ];
    }
}
