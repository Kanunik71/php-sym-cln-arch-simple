<?php

declare(strict_types=1);

namespace App\Infrastructure\Outbox;

use App\Application\Enum\Outbox\OutboxTypeEnum;
use App\Application\Model\Outbox\OutboxIntentModel;

/**
 * Internal Infrastructure contract of an outbox effect executor.
 */
interface OutboxHandlerInterface
{
    /**
     * @return list<OutboxTypeEnum>
     */
    public function types(): array;

    public function handle(OutboxIntentModel $intent): void;
}
