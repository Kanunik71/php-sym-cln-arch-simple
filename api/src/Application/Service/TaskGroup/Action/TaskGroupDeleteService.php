<?php

declare(strict_types=1);

namespace App\Application\Service\TaskGroup\Action;

use App\Application\Exception\Task\TaskNotFoundException;
use App\Application\Exception\TaskGroup\TaskGroupNotFoundException;
use App\Application\Policy\Task\TaskAccessPolicy;
use App\Application\Policy\TaskGroup\TaskGroupAccessPolicy;
use App\Application\Port\Task\TaskRepositoryInterface;
use App\Application\Port\TaskGroup\TaskGroupRepositoryInterface;
use App\Application\Port\TaskGroup\TaskGroupTaskLinkInterface;
use App\Application\Port\TransactionManagerInterface;

final readonly class TaskGroupDeleteService
{
    public function __construct(
        private TaskAccessPolicy $taskAccessPolicy,
        private TaskGroupAccessPolicy $taskGroupAccessPolicy,
        private TaskRepositoryInterface $taskRepository,
        private TaskGroupRepositoryInterface $taskGroupRepository,
        private TaskGroupTaskLinkInterface $taskGroupTaskLink,
        private TransactionManagerInterface $transactionManager,
    ) {
    }

    public function execute(string $userId, string $taskId, string $taskGroupId): void
    {
        $task = $this->taskRepository->findById($taskId) ?? throw TaskNotFoundException::forResource($taskId);

        $this->taskAccessPolicy->assertUserCanAccess($this->taskRepository->listUsers($task->id), $userId);

        $taskGroup = $this->taskGroupRepository->findById($taskGroupId) ?? throw TaskGroupNotFoundException::forResource($taskGroupId);

        $this->taskGroupAccessPolicy->assertOwner($taskGroup->ownerId, $userId);
        $this->taskGroupAccessPolicy->assertContainsTask(
            $taskGroupId,
            $this->taskGroupTaskLink->contains($taskGroupId, $taskId),
        );

        $this->transactionManager->run(
            function () use ($taskGroup): void {
                $this->taskGroupRepository->delete($taskGroup);
            },
        );
    }
}
