<?php

declare(strict_types=1);

namespace App\Application\UseCase\TaskGroup\Action;

use App\Application\Event\TaskGroup\TaskGroupRecalculationByGroupIdsRequestedEvent;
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

final readonly class TaskGroupCreateUseCase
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
        $taskGroup = TaskGroupModel::create(name: $model->name, ownerId: $userId);

        $savedTaskGroup = $this->transactionManager->run(
            function () use ($taskGroup, $taskIds, $taskId, $userId): TaskGroupModel {
                // --- LOCK ---
                $tasksById = $this->taskRepository->lockForKeyShareByIds($taskIds);
                $usersByTaskId = $this->taskRepository->lockUsersForKeyShareByTaskIds($taskIds);

                // --- CHECK ---
                $this->taskAccessPolicy->assertTasksAccessible(
                    $taskIds,
                    $tasksById,
                    $usersByTaskId,
                    $taskId,
                    $userId,
                );

                // --- MUTATE ---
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
}
