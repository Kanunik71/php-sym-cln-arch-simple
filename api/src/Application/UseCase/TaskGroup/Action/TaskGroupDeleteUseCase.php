<?php

declare(strict_types=1);

namespace App\Application\UseCase\TaskGroup\Action;

use App\Application\Exception\TaskGroup\TaskGroupNotFoundException;
use App\Application\Policy\Task\TaskAccessPolicy;
use App\Application\Policy\TaskGroup\TaskGroupAccessPolicy;
use App\Application\Port\Task\TaskLockInterface;
use App\Application\Port\TaskGroup\TaskGroupLockInterface;
use App\Application\Port\TaskGroup\TaskGroupRepositoryInterface;
use App\Application\Port\TaskGroup\TaskGroupTaskLinkInterface;
use App\Application\Port\TransactionManagerInterface;

final readonly class TaskGroupDeleteUseCase
{
    public function __construct(
        private TaskAccessPolicy $taskAccessPolicy,
        private TaskLockInterface $taskLock,
        private TaskGroupAccessPolicy $taskGroupAccessPolicy,
        private TaskGroupRepositoryInterface $taskGroupRepository,
        private TaskGroupLockInterface $taskGroupLock,
        private TaskGroupTaskLinkInterface $taskGroupTaskLink,
        private TransactionManagerInterface $transactionManager,
    ) {
    }

    public function execute(string $userId, string $taskId, string $taskGroupId): void
    {
        $this->transactionManager->run(
            function () use ($userId, $taskId, $taskGroupId): void {
                // --- LOCK ---
                $tasksById = $this->taskLock->lockForKeyShareByIds([$taskId]);
                $usersByTaskId = $this->taskLock->lockUsersForKeyShareByTaskIds([$taskId]);
                $taskGroup = $this->taskGroupLock->lockForUpdateByIds([$taskGroupId])[$taskGroupId]
                    ?? throw TaskGroupNotFoundException::forResource($taskGroupId);

                // --- CHECK ---
                $this->taskAccessPolicy->assertTasksAccessible(
                    [$taskId],
                    $tasksById,
                    $usersByTaskId,
                    $taskId,
                    $userId,
                );
                $this->taskGroupAccessPolicy->assertOwner($taskGroup->ownerId, $userId);
                $this->taskGroupAccessPolicy->assertContainsTask(
                    $taskGroupId,
                    $this->taskGroupTaskLink->contains($taskGroupId, $taskId),
                );

                // --- MUTATE ---
                $this->taskGroupRepository->delete($taskGroup);
            },
        );
    }
}
