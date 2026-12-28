<?php

declare(strict_types=1);

namespace App\Infrastructure\Messaging\TaskGroup\Handler;

use App\Application\Event\TaskGroup\TaskGroupRecalculationByTaskRequestedEvent;
use App\Application\Port\TaskGroup\TaskGroupMutexInterface;
use App\Application\UseCase\TaskGroup\Action\TaskGroupRecalculationUseCase;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Recalculates the groups of a task.
 *
 * Only one channel is processed at a time: the consumer takes the mutex, not
 * the producer (an HTTP request cannot hold the mutex until the async work
 * finishes). If the mutex is held, the message is skipped — a recalculation is
 * already running.
 */
#[AsMessageHandler]
final readonly class RecalculateTaskGroupsByTaskMessageHandler
{
    public function __construct(
        private TaskGroupRecalculationUseCase $recalculationUseCase,
        private TaskGroupMutexInterface $taskGroupMutex,
    ) {
    }

    public function __invoke(TaskGroupRecalculationByTaskRequestedEvent $event): void
    {
        $handle = $this->taskGroupMutex->acquireByTaskId($event->taskId);

        if ($handle === null) {
            return;
        }

        $refresh = function () use ($handle): void {
            $handle->refresh();
        };

        try {
            $this->recalculationUseCase->recalculateByTaskId($event->taskId, $event->accountId, $refresh);
        } finally {
            $handle->release();
        }
    }
}
