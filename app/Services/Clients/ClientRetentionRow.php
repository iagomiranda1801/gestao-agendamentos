<?php

namespace App\Services\Clients;

use App\Enums\ClientRetentionBand;

final readonly class ClientRetentionRow
{
    public function __construct(
        public int $clientId,
        public string $name,
        public ?string $phone,
        public bool $marketingOptIn,
        public ?string $lastService,
        public string $lastVisitAt,
        public int $daysSince,
        public int $rhythmDays,
        public int $visits,
        public float $totalSpent,
        public float $averageTicket,
        public float $monthlyValue,
        public int $overdueDays,
        public ClientRetentionBand $band,
        public float $priority,
    ) {}

    /** @return array<string, bool|float|int|string|null> */
    public function toArray(): array
    {
        return [...get_object_vars($this), 'band' => $this->band->value];
    }

    /** @param array<string, bool|float|int|string|null> $data */
    public static function fromArray(array $data): self
    {
        $data['band'] = ClientRetentionBand::from($data['band']);

        return new self(...$data);
    }
}
