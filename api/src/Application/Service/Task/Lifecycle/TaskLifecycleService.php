<?php

declare(strict_types=1);

namespace App\Application\Service\Task\Lifecycle;

use App\Application\Event\Task\TaskCreatedEvent;
use App\Application\Event\TaskGroup\TaskGroupRecalculationByTaskRequestedEvent;
use App\Application\Model\Task\TaskModel;
use App\Application\Port\Outbox\OutboxRepositoryInterface;

final readonly class TaskLifecycleService
{
    public function __construct(
        private OutboxRepositoryInterface $outbox,
    ) {
    }

    /**
     * Records the task event in the outbox; called inside the write transaction.
     */
    public function afterTaskPersisted(TaskModel $task, bool $created = false): void
    {
        if ($created) {
            $this->outbox->addMessage(new TaskCreatedEvent(
                taskId: $task->id,
                name: $task->name,
                estimateTime: $task->estimateTime,
                parentId: $task->parentId,
            ));

            return;
        }

        $this->outbox->addMessage(new TaskGroupRecalculationByTaskRequestedEvent(taskId: $task->id));
    }
}
