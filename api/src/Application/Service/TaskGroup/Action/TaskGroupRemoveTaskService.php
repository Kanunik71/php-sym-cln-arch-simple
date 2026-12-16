<?php

declare(strict_types=1);

namespace App\Application\Service\TaskGroup\Action;

use App\Application\Event\TaskGroup\TaskGroupRecalculationByGroupIdsRequestedEvent;
use App\Application\Exception\TaskGroup\TaskGroupNotFoundException;
use App\Application\Mapper\TaskGroup\TaskGroupViewModelMapper;
use App\Application\Model\TaskGroup\Read\TaskGroupViewModel;
use App\Application\Model\TaskGroup\TaskGroupModel;
use App\Application\Policy\TaskGroup\TaskGroupAccessPolicy;
use App\Application\Port\Outbox\OutboxRepositoryInterface;
use App\Application\Port\TaskGroup\TaskGroupRepositoryInterface;
use App\Application\Port\TaskGroup\TaskGroupTaskLinkInterface;
use App\Application\Port\TransactionManagerInterface;
use App\Application\Service\Task\Lifecycle\TaskReferenceService;

final readonly class TaskGroupRemoveTaskService
{
    public function __construct(
        private TaskReferenceService $taskReferenceService,
        private TaskGroupAccessPolicy $taskGroupAccessPolicy,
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
        $taskGroup = $this->transactionManager->run(
            function () use ($userId, $taskId, $taskGroupId, $removeTaskId): TaskGroupModel {
                $this->taskReferenceService->lockForUpdateAndAssertAccessible([$taskId], $taskId, $userId);

                $taskGroup = $this->taskGroupRepository->lockForKeyShareByIds([$taskGroupId])[$taskGroupId]
                    ?? throw TaskGroupNotFoundException::forResource($taskGroupId);
                $this->taskGroupAccessPolicy->assertOwner($taskGroup->ownerId, $userId);
                $this->taskGroupAccessPolicy->assertContainsTask(
                    $taskGroupId,
                    $this->taskGroupTaskLink->contains($taskGroupId, $taskId),
                );

                if (!$this->taskGroupTaskLink->contains($taskGroupId, $removeTaskId)) {
                    return $taskGroup;
                }

                $this->taskGroupTaskLink->detach($taskGroupId, $removeTaskId);
                $this->outbox->addMessage(new TaskGroupRecalculationByGroupIdsRequestedEvent(
                    taskGroupIds: [$taskGroupId],
                ));

                return $taskGroup;
            },
        );

        return TaskGroupViewModelMapper::fromModel($taskGroup);
    }
}
