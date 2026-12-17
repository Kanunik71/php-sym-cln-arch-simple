<?php

declare(strict_types=1);

namespace App\Application\Port\Messaging;

/**
 * Message bus: the single entry point from Application into async.
 *
 * Application does not know about Messenger — the adapter implementation lives in
 * Infrastructure, the contract is here.
 */
interface MessageBusInterface
{
    /**
     * @param string|null $idempotencyKey stable id of the logical intent; adapters
     *                                    transport it to consumers (AMQP `message_id`)
     */
    public function dispatch(object $message, ?string $idempotencyKey = null): void;
}
