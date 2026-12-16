<?php

declare(strict_types=1);

namespace App\Application\Service\TaskGroup\Action;

use App\Application\Exception\TaskGroup\TaskGroupNotFoundException;
use App\Application\Policy\TaskGroup\TaskGroupAccessPolicy;
use App\Application\Port\TaskGroup\TaskGroupRepositoryInterface;
use App\Application\Port\TaskGroup\TaskGroupTaskLinkInterface;
use App\Application\Port\TransactionManagerInterface;
use App\Application\Service\Task\Lifecycle\TaskReferenceService;

final readonly class TaskGroupDeleteService
{
    public function __construct(
        private TaskReferenceService $taskReferenceService,
        private TaskGroupAccessPolicy $taskGroupAccessPolicy,
        private TaskGroupRepositoryInterface $taskGroupRepository,
        private TaskGroupTaskLinkInterface $taskGroupTaskLink,
        private TransactionManagerInterface $transactionManager,
    ) {
    }

    public function execute(string $userId, string $taskId, string $taskGroupId): void
    {
        $this->transactionManager->run(
            function () use ($userId, $taskId, $taskGroupId): void {
                $this->taskReferenceService->lockForUpdateAndAssertAccessible([$taskId], $taskId, $userId);

                $taskGroup = $this->taskGroupRepository->lockForUpdateByIds([$taskGroupId])[$taskGroupId]
                    ?? throw TaskGroupNotFoundException::forResource($taskGroupId);

                $this->taskGroupAccessPolicy->assertOwner($taskGroup->ownerId, $userId);
                $this->taskGroupAccessPolicy->assertContainsTask(
                    $taskGroupId,
                    $this->taskGroupTaskLink->contains($taskGroupId, $taskId),
                );

                $this->taskGroupRepository->delete($taskGroup);
            },
        );
    }
}
