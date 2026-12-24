<?php

declare(strict_types=1);

namespace App\Application\Model\Outbox;

use App\Application\Enum\Outbox\OutboxTypeEnum;

/**
 * Producer-side outbox message: contract type plus the typed payload object
 * whose shape is validated for this type by the outbox payload mapper.
 */
final readonly class OutboxMessageModel
{
    public function __construct(
        public OutboxTypeEnum $type,
        public object $payload,
    ) {
    }
}
