<?php

declare(strict_types=1);

namespace App\Application\Service\Task\Lifecycle;

use App\Application\Event\Task\TaskCreatedEvent;
use App\Application\Event\TaskGroup\TaskGroupRecalculationByGroupIdsRequestedEvent;
use App\Application\Event\TaskGroup\TaskGroupRecalculationByTaskRequestedEvent;
use App\Application\Model\Task\TaskModel;
use App\Application\Port\Asset\AssetTaskLinkInterface;
use App\Application\Port\Outbox\OutboxRepositoryInterface;
use App\Application\Port\Task\TaskRepositoryInterface;
use App\Application\Port\TaskGroup\TaskGroupRepositoryInterface;
use App\Application\Port\TaskGroup\TaskGroupTaskLinkInterface;
use App\Application\Utils\Collection\ArrayUtils;

final readonly class TaskLifecycleService
{
    public function __construct(
        private OutboxRepositoryInterface $outbox,
        private TaskRepositoryInterface $taskRepository,
        private TaskGroupRepositoryInterface $taskGroupRepository,
        private TaskGroupTaskLinkInterface $taskGroupTaskLink,
        private AssetTaskLinkInterface $assetTaskLink,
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

    /**
     * Removes the user from a locked task's membership; called inside the write transaction.
     */
    public function unassignUser(TaskModel $task, string $userId): void
    {
        $users = TaskUserListService::unassign(
            $this->taskRepository->listUsers($task->id),
            $userId,
        );
        $this->taskRepository->save($task, $users);
    }

    /**
     * Deletes an already locked task together with its group/asset links and
     * queues recalculation of affected groups; called inside the write transaction.
     */
    public function deleteRecords(TaskModel $task): void
    {
        $affectedGroupIds = ArrayUtils::ids(
            $this->taskGroupRepository->listByTaskId($task->id),
        );

        $affectedAssetIds = $this->assetTaskLink->listAssetIdsByTaskId($task->id);

        foreach ($affectedGroupIds as $taskGroupId) {
            $this->taskGroupTaskLink->detach($taskGroupId, $task->id);
        }

        foreach ($affectedAssetIds as $assetId) {
            $this->assetTaskLink->detach($assetId, $task->id);
        }

        $this->taskRepository->delete($task);

        if ($affectedGroupIds !== []) {
            $this->outbox->addMessage(new TaskGroupRecalculationByGroupIdsRequestedEvent(
                taskGroupIds: $affectedGroupIds,
            ));
        }
    }
}
