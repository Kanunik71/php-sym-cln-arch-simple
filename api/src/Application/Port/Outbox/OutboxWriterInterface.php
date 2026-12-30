<?php

declare(strict_types=1);

namespace App\Application\Port\Outbox;

use App\Application\Enum\Outbox\OutboxTypeEnum;
use App\Application\Model\Outbox\OutboxMessageModel;

/**
 * Producer-facing port: records post-commit effects inside the caller's
 * transaction. The type and its typed payload object are mapped to the row
 * contract by the outbox persistence adapter; delivery is owned by the relay worker.
 */
interface OutboxWriterInterface
{
    public function addMessage(OutboxTypeEnum $type, object $payload): void;

    /**
     * Records a batch of effects; an empty list is a no-op.
     *
     * @param list<OutboxMessageModel> $messages
     */
    public function addMessages(array $messages): void;
}
