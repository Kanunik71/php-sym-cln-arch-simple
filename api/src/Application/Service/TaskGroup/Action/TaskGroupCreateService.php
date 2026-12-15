<?php

declare(strict_types=1);

namespace App\Application\Service\TaskGroup\Action;

use App\Application\Event\TaskGroup\TaskGroupRecalculationByGroupIdsRequestedEvent;
use App\Application\Exception\Task\TaskNotFoundException;
use App\Application\Mapper\TaskGroup\TaskGroupViewModelMapper;
use App\Application\Model\TaskGroup\Action\TaskGroupCreateModel;
use App\Application\Model\TaskGroup\Read\TaskGroupViewModel;
use App\Application\Model\TaskGroup\TaskGroupModel;
use App\Application\Policy\Task\TaskAccessPolicy;
use App\Application\Port\Outbox\OutboxRepositoryInterface;
use App\Application\Port\Task\TaskRepositoryInterface;
use App\Application\Port\TaskGroup\TaskGroupRepositoryInterface;
use App\Application\Port\TaskGroup\TaskGroupTaskLinkInterface;
use App\Application\Port\TransactionManagerInterface;

final readonly class TaskGroupCreateService
{
    public function __construct(
        private TaskAccessPolicy $taskAccessPolicy,
        private TaskRepositoryInterface $taskRepository,
        private TaskGroupRepositoryInterface $taskGroupRepository,
        private TaskGroupTaskLinkInterface $taskGroupTaskLink,
        private OutboxRepositoryInterface $outbox,
        private TransactionManagerInterface $transactionManager,
    ) {
    }

    /**
     * `$taskId` is the task addressed by the route (`POST /api/tasks/{taskId}/task-groups`):
     * its absence is a missing request resource (404), not a broken payload.
     * Without it the group is composed from `taskIds` of the payload (400 on an unknown id).
     */
    public function execute(TaskGroupCreateModel $model, string $userId, ?string $taskId = null): TaskGroupViewModel
    {
        $taskIds = $taskId === null ? $model->taskIds : [$taskId];

        if ($taskId === null) {
            $this->assertRelatedTasksAccessible($model->taskIds, $userId);
        } else {
            $this->assertRouteTaskAccessible($taskId, $userId);
        }

        $taskGroup = TaskGroupModel::create(name: $model->name, ownerId: $userId);

        $savedTaskGroup = $this->transactionManager->run(
            function () use ($taskGroup, $taskIds): TaskGroupModel {
                $saved = $this->taskGroupRepository->save($taskGroup);
                $this->taskGroupTaskLink->replace($saved->id, $taskIds);

                if ($taskIds !== []) {
                    $this->outbox->addMessage(new TaskGroupRecalculationByGroupIdsRequestedEvent(
                        taskGroupIds: [$saved->id],
                    ));
                }

                return $saved;
            },
        );

        return TaskGroupViewModelMapper::fromModel($savedTaskGroup);
    }

    private function assertRouteTaskAccessible(string $taskId, string $userId): void
    {
        $task = $this->taskRepository->findById($taskId) ?? throw TaskNotFoundException::forResource($taskId);

        $this->taskAccessPolicy->assertUserCanAccess($this->taskRepository->listUsers($task->id), $userId);
    }

    /**
     * @param list<string> $taskIds
     */
    private function assertRelatedTasksAccessible(array $taskIds, string $userId): void
    {
        foreach ($taskIds as $taskId) {
            $task = $this->taskRepository->findById($taskId) ?? throw TaskNotFoundException::forPayload($taskId);

            $this->taskAccessPolicy->assertUserCanAccess($this->taskRepository->listUsers($task->id), $userId);
        }
    }
}
