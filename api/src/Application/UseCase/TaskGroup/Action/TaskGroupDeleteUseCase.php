<?php

declare(strict_types=1);

namespace App\Application\UseCase\TaskGroup\Action;

use App\Application\Cache\TaskGroup\TaskGroupSummaryCache;
use App\Application\Exception\Task\TaskNotFoundException;
use App\Application\Exception\Task\UnauthorizedTaskAccessException;
use App\Application\Exception\TaskGroup\TaskGroupNotFoundException;
use App\Application\Exception\TaskGroup\UnauthorizedTaskGroupAccessException;
use App\Application\Policy\Task\TaskAccessPolicy;
use App\Application\Policy\TaskGroup\TaskGroupAccessPolicy;
use App\Application\Port\Task\TaskLockInterface;
use App\Application\Port\TaskGroup\TaskGroupLockInterface;
use App\Application\Port\TaskGroup\TaskGroupTaskLinkInterface;
use App\Application\Port\Transaction\TransactionManagerInterface;
use App\Application\Service\TaskGroup\Lifecycle\TaskGroupLifecycleService;

final readonly class TaskGroupDeleteUseCase
{
    public function __construct(
        private TaskAccessPolicy $taskAccessPolicy,
        private TaskLockInterface $taskLock,
        private TaskGroupAccessPolicy $taskGroupAccessPolicy,
        private TaskGroupLifecycleService $taskGroupLifecycleService,
        private TaskGroupLockInterface $taskGroupLock,
        private TaskGroupTaskLinkInterface $taskGroupTaskLink,
        private TaskGroupSummaryCache $summaryCache,
        private TransactionManagerInterface $transactionManager,
    ) {
    }

    public function execute(
        string $userId,
        string $taskId,
        string $taskGroupId,
        string $accountId,
    ): void {
        $this->transactionManager->run(
            function () use ($userId, $taskId, $taskGroupId, $accountId): void {
                // --- LOCK ---
                $tasksById = $this->taskLock->lockForKeyShareByIds([$taskId], $accountId);
                $usersByTaskId = $this->taskLock->lockUsersForKeyShareByTaskIds([$taskId], $accountId);
                $taskGroup = $this->taskGroupLock->lockForUpdateByIds([$taskGroupId], $accountId)[$taskGroupId]
                    ?? throw TaskGroupNotFoundException::forResource($taskGroupId);

                // --- CHECK ---
                if (!isset($tasksById[$taskId])) {
                    throw TaskNotFoundException::forResource($taskId);
                }
                if (!$this->taskAccessPolicy->canAccess($usersByTaskId[$taskId] ?? [], $userId)) {
                    throw UnauthorizedTaskAccessException::create();
                }
                if (!$this->taskGroupAccessPolicy->isOwner($taskGroup->ownerId, $userId)) {
                    throw UnauthorizedTaskGroupAccessException::create();
                }
                if (!$this->taskGroupTaskLink->contains($taskGroupId, $taskId)) {
                    throw TaskGroupNotFoundException::forResource($taskGroupId);
                }

                // --- MUTATE ---
                $this->taskGroupLifecycleService->delete($taskGroup);
            },
        );

        $this->summaryCache->invalidate($accountId);
    }
}
