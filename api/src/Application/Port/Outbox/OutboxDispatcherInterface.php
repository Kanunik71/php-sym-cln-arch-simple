<?php

declare(strict_types=1);

namespace App\Application\Port\Outbox;

use App\Application\Model\Outbox\OutboxIntentModel;

/**
 * Outbox delivery port: the relay hands each claimed intent to the dispatcher,
 * which routes it by `type` to the matching handler. A thrown exception is a
 * failed delivery attempt (retried with backoff, eventually dead).
 */
interface OutboxDispatcherInterface
{
    public function deliver(OutboxIntentModel $intent): void;
}
