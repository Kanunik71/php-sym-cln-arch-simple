<?php

declare(strict_types=1);

namespace App\Application\Model\Outbox;

use App\Application\Enum\Outbox\OutboxTypeEnum;

/**
 * Pending unit-of-work effect read from the outbox by the relay worker.
 *
 * `type` is the typed contract discriminator from `OutboxTypeEnum`; `payload`
 * is an opaque JSON string decoded by the handler of that type.
 */
final readonly class OutboxIntentModel
{
    public function __construct(
        public string $id,
        public OutboxTypeEnum $type,
        public string $payload,
        public int $attempts,
    ) {
    }
}
