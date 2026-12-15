<?php

declare(strict_types=1);

namespace App\Application\Service\TaskGroup\Action;

use App\Application\Event\TaskGroup\TaskGroupRecalculationByGroupIdsRequestedEvent;
use App\Application\Exception\Task\TaskNotFoundException;
use App\Application\Exception\TaskGroup\TaskGroupNotFoundException;
use App\Application\Mapper\TaskGroup\TaskGroupViewModelMapper;
use App\Application\Model\TaskGroup\Read\TaskGroupViewModel;
use App\Application\Policy\Task\TaskAccessPolicy;
use App\Application\Policy\TaskGroup\TaskGroupAccessPolicy;
use App\Application\Port\Outbox\OutboxRepositoryInterface;
use App\Application\Port\Task\TaskRepositoryInterface;
use App\Application\Port\TaskGroup\TaskGroupRepositoryInterface;
use App\Application\Port\TaskGroup\TaskGroupTaskLinkInterface;
use App\Application\Port\TransactionManagerInterface;

final readonly class TaskGroupRemoveTaskService
{
    public function __construct(
        private TaskAccessPolicy $taskAccessPolicy,
        private TaskGroupAccessPolicy $taskGroupAccessPolicy,
        private TaskRepositoryInterface $taskRepository,
        private TaskGroupRepositoryInterface $taskGroupRepository,
        private TaskGroupTaskLinkInterface $taskGroupTaskLink,
        private OutboxRepositoryInterface $outbox,
        private TransactionManagerInterface $transactionManager,
    ) {
    }

    public function execute(
        string $userId,
        string $taskId,
        string $taskGroupId,
        string $removeTaskId,
    ): TaskGroupViewModel {
        $task = $this->taskRepository->findById($taskId) ?? throw TaskNotFoundException::forResource($taskId);

        $this->taskAccessPolicy->assertUserCanAccess($this->taskRepository->listUsers($task->id), $userId);

        $taskGroup = $this->taskGroupRepository->findById($taskGroupId) ?? throw TaskGroupNotFoundException::forResource($taskGroupId);

        $this->taskGroupAccessPolicy->assertOwner($taskGroup->ownerId, $userId);
        $this->taskGroupAccessPolicy->assertContainsTask(
            $taskGroupId,
            $this->taskGroupTaskLink->contains($taskGroupId, $taskId),
        );

        if (!$this->taskGroupTaskLink->contains($taskGroupId, $removeTaskId)) {
            return TaskGroupViewModelMapper::fromModel($taskGroup);
        }

        $this->transactionManager->run(
            function () use ($taskGroupId, $removeTaskId): void {
                $this->taskGroupTaskLink->detach($taskGroupId, $removeTaskId);
                $this->outbox->addMessage(new TaskGroupRecalculationByGroupIdsRequestedEvent(
                    taskGroupIds: [$taskGroupId],
                ));
            },
        );

        return TaskGroupViewModelMapper::fromModel($taskGroup);
    }
}
