<?php

declare(strict_types=1);

namespace App\Infrastructure\Messaging;

use App\Application\Port\Messaging\MessageBusInterface;
use Symfony\Component\Messenger\Bridge\Amqp\Transport\AmqpStamp;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface as SymfonyMessageBusInterface;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;

/**
 * Adapter of the Application port over Symfony Messenger.
 *
 * Routing messages to transports lives in `config/packages/messenger.yaml`.
 * The idempotency key is carried as the standard AMQP `message_id` property
 * (and the transport message id stamp) so consumers can deduplicate retries
 * and redeliveries of the same outbox intent.
 */
final readonly class MessengerMessageBus implements MessageBusInterface
{
    public function __construct(
        private SymfonyMessageBusInterface $messageBus,
    ) {
    }

    public function dispatch(object $message, ?string $idempotencyKey = null): void
    {
        $envelope = new Envelope($message);

        if ($idempotencyKey !== null) {
            $envelope = $envelope->with(
                new AmqpStamp(attributes: ['message_id' => $idempotencyKey]),
                new TransportMessageIdStamp($idempotencyKey),
            );
        }

        $this->messageBus->dispatch($envelope);
    }
}
