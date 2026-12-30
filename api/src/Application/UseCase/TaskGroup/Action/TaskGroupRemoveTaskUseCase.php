<?php

declare(strict_types=1);

namespace App\Application\UseCase\TaskGroup\Action;

use App\Application\Cache\TaskGroup\TaskGroupSummaryCache;
use App\Application\Enum\Outbox\OutboxTypeEnum;
use App\Application\Event\TaskGroup\TaskGroupRecalculationByGroupIdsRequestedEvent;
use App\Application\Exception\Task\TaskNotFoundException;
use App\Application\Exception\Task\UnauthorizedTaskAccessException;
use App\Application\Exception\TaskGroup\TaskGroupNotFoundException;
use App\Application\Exception\TaskGroup\UnauthorizedTaskGroupAccessException;
use App\Application\Mapper\TaskGroup\TaskGroupViewModelMapper;
use App\Application\Model\TaskGroup\Read\TaskGroupViewModel;
use App\Application\Model\TaskGroup\TaskGroupModel;
use App\Application\Policy\Task\TaskAccessPolicy;
use App\Application\Policy\TaskGroup\TaskGroupAccessPolicy;
use App\Application\Port\Outbox\OutboxWriterInterface;
use App\Application\Port\Task\TaskLockInterface;
use App\Application\Port\TaskGroup\TaskGroupLockInterface;
use App\Application\Port\TaskGroup\TaskGroupTaskLinkInterface;
use App\Application\Port\Transaction\TransactionManagerInterface;

final readonly class TaskGroupRemoveTaskUseCase
{
    public function __construct(
        private TaskAccessPolicy $taskAccessPolicy,
        private TaskLockInterface $taskLock,
        private TaskGroupAccessPolicy $taskGroupAccessPolicy,
        private TaskGroupLockInterface $taskGroupLock,
        private TaskGroupTaskLinkInterface $taskGroupTaskLink,
        private OutboxWriterInterface $outbox,
        private TaskGroupSummaryCache $summaryCache,
        private TransactionManagerInterface $transactionManager,
    ) {
    }

    public function execute(
        string $userId,
        string $taskId,
        string $taskGroupId,
        string $removeTaskId,
        string $accountId,
    ): TaskGroupViewModel {
        $taskGroup = $this->transactionManager->run(
            function () use ($userId, $taskId, $taskGroupId, $removeTaskId, $accountId): TaskGroupModel {
                // --- LOCK ---
                $tasksById = $this->taskLock->lockForKeyShareByIds([$taskId], $accountId);
                $usersByTaskId = $this->taskLock->lockUsersForKeyShareByTaskIds([$taskId], $accountId);
                $taskGroup = $this->taskGroupLock->lockForKeyShareByIds([$taskGroupId], $accountId)[$taskGroupId]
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
                if (!$this->taskGroupTaskLink->contains($taskGroupId, $removeTaskId)) {
                    return $taskGroup;
                }

                $this->taskGroupTaskLink->detach($taskGroupId, $removeTaskId);
                $this->outbox->addMessage(
                    OutboxTypeEnum::TaskGroupRecalculationByGroupIdsRequested,
                    new TaskGroupRecalculationByGroupIdsRequestedEvent(
                        accountId: $accountId,
                        taskGroupIds: [$taskGroupId],
                    ),
                );

                return $taskGroup;
            },
        );

        $this->summaryCache->invalidate($accountId);

        return TaskGroupViewModelMapper::fromModel($taskGroup);
    }
}
