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
}
