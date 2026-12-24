<?php

declare(strict_types=1);

namespace App\Infrastructure\Outbox\Handler;

use App\Application\Enum\Outbox\OutboxTypeEnum;
use App\Application\Model\Outbox\OutboxIntentModel;
use App\Application\Port\Messaging\MessageBusInterface;
use App\Infrastructure\Outbox\OutboxHandlerInterface;
use App\Infrastructure\Outbox\OutboxPayloadMapper;

/**
 * Decodes an event payload and dispatches it to the message bus; the intent id
 * travels as the message idempotency key.
 */
final readonly class DispatchMessageOutboxHandler implements OutboxHandlerInterface
{
    public function __construct(
        private OutboxPayloadMapper $payloadMapper,
        private MessageBusInterface $messageBus,
    ) {
    }

    public function types(): array
    {
        return OutboxTypeEnum::eventTypes();
    }

    public function handle(OutboxIntentModel $intent): void
    {
        $message = $this->payloadMapper->decode($intent->type, $intent->payload);

        $this->messageBus->dispatch($message, $intent->id);
    }
}
