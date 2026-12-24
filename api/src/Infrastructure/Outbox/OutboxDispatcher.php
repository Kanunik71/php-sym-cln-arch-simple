<?php

declare(strict_types=1);

namespace App\Infrastructure\Outbox;

use App\Application\Model\Outbox\OutboxIntentModel;
use App\Application\Port\Outbox\OutboxDispatcherInterface;
use LogicException;

/**
 * Routes an outbox intent to the handler registered for its `type`.
 */
final readonly class OutboxDispatcher implements OutboxDispatcherInterface
{
    /** @var array<string, OutboxHandlerInterface> */
    private array $handlers;

    /**
     * @param iterable<OutboxHandlerInterface> $handlers
     */
    public function __construct(iterable $handlers)
    {
        $map = [];

        foreach ($handlers as $handler) {
            foreach ($handler->types() as $type) {
                $key = $type->value;

                if (isset($map[$key])) {
                    throw new LogicException(sprintf('Duplicate outbox handler for type "%s".', $key));
                }

                $map[$key] = $handler;
            }
        }

        $this->handlers = $map;
    }

    public function deliver(OutboxIntentModel $intent): void
    {
        $type = $intent->type->value;
        $handler = $this->handlers[$type]
            ?? throw new LogicException(sprintf('Unsupported outbox intent type "%s".', $type));

        $handler->handle($intent);
    }
}
