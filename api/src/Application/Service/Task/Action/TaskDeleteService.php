<?php

declare(strict_types=1);

namespace App\Application\Service\Task\Action;

use App\Application\Exception\Task\TaskNotFoundException;
use App\Application\Policy\Task\TaskAccessPolicy;
use App\Application\Port\Task\TaskRepositoryInterface;
use App\Application\Port\TransactionManagerInterface;
use App\Application\Service\Task\Lifecycle\TaskLifecycleService;

final readonly class TaskDeleteService
{
    public function __construct(
        private TaskAccessPolicy $taskAccessPolicy,
        private TaskRepositoryInterface $taskRepository,
        private TaskLifecycleService $taskLifecycleService,
        private TransactionManagerInterface $transactionManager,
    ) {
    }

    public function execute(string $taskId, string $userId): void
    {
        $this->transactionManager->run(
            function () use ($taskId, $userId): void {
                $task = $this->taskRepository->lockForUpdateByIds([$taskId])[$taskId]
                    ?? throw TaskNotFoundException::forResource($taskId);

                $this->taskAccessPolicy->assertOwner($task->ownerId, $userId);
                $this->taskLifecycleService->deleteRecords($task);
            },
        );
    }
}
