<?php

declare(strict_types=1);

namespace App\Infrastructure\Messaging\TaskGroup\Handler;

use App\Application\Event\TaskGroup\TaskGroupRecalculationByGroupIdsRequestedEvent;
use App\Application\Port\TaskGroup\TaskGroupMutexInterface;
use App\Application\UseCase\TaskGroup\Action\TaskGroupRecalculationUseCase;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Recalculates the requested groups.
 *
 * Only one channel is processed at a time: the consumer takes the mutex, not
 * the producer (an HTTP request cannot hold the mutex until the async work
 * finishes). If the mutex is held, the message is skipped — a recalculation is
 * already running.
 */
#[AsMessageHandler]
final readonly class RecalculateTaskGroupsByGroupIdsMessageHandler
{
    public function __construct(
        private TaskGroupRecalculationUseCase $recalculationUseCase,
        private TaskGroupMutexInterface $taskGroupMutex,
    ) {
    }

    public function __invoke(TaskGroupRecalculationByGroupIdsRequestedEvent $event): void
    {
        $handle = $this->taskGroupMutex->acquireByGroupIds($event->taskGroupIds);

        if ($handle === null) {
            return;
        }

        $refresh = function () use ($handle): void {
            $handle->refresh();
        };

        try {
            $this->recalculationUseCase->recalculateByGroupIds($event->taskGroupIds, $event->accountId, $refresh);
        } finally {
            $handle->release();
        }
    }
}
