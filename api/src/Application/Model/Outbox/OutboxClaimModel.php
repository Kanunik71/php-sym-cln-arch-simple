<?php

declare(strict_types=1);

namespace App\Application\Model\Outbox;

use DateTimeImmutable;

/**
 * Batch of intents leased to the relay worker, fenced by `claimToken`.
 */
final readonly class OutboxClaimModel
{
    /**
     * @param list<OutboxIntentModel> $intents
     */
    public function __construct(
        public string $claimToken,
        public DateTimeImmutable $leaseUntil,
        public array $intents,
    ) {
    }
}
