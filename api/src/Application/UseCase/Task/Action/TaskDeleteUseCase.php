<?php

declare(strict_types=1);

namespace App\Application\UseCase\Task\Action;

use App\Application\Exception\Task\TaskNotFoundException;
use App\Application\Exception\Task\UnauthorizedTaskAccessException;
use App\Application\Policy\Task\TaskAccessPolicy;
use App\Application\Port\Task\TaskLockInterface;
use App\Application\Port\Transaction\TransactionManagerInterface;
use App\Application\Service\Task\Lifecycle\TaskLifecycleService;

final readonly class TaskDeleteUseCase
{
    public function __construct(
        private TaskAccessPolicy $taskAccessPolicy,
        private TaskLockInterface $taskLock,
        private TaskLifecycleService $taskLifecycleService,
        private TransactionManagerInterface $transactionManager,
    ) {
    }

    public function execute(string $taskId, string $userId, string $accountId): void
    {
        $this->transactionManager->run(
            function () use ($taskId, $userId, $accountId): void {
                $task = $this->taskLock->lockForUpdateByIds([$taskId], $accountId)[$taskId]
                    ?? throw TaskNotFoundException::forResource($taskId);

                if (!$this->taskAccessPolicy->isOwner($task->ownerId, $userId)) {
                    throw UnauthorizedTaskAccessException::create();
                }
                $this->taskLifecycleService->delete($task);
            },
        );
    }
}
