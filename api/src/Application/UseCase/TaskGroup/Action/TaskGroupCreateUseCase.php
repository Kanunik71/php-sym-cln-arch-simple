<?php

declare(strict_types=1);

namespace App\Application\UseCase\TaskGroup\Action;

use App\Application\Cache\TaskGroup\TaskGroupSummaryCache;
use App\Application\Enum\Outbox\OutboxTypeEnum;
use App\Application\Event\TaskGroup\TaskGroupRecalculationByGroupIdsRequestedEvent;
use App\Application\Exception\Task\TaskNotFoundException;
use App\Application\Exception\Task\UnauthorizedTaskAccessException;
use App\Application\Mapper\TaskGroup\TaskGroupViewModelMapper;
use App\Application\Model\TaskGroup\Action\TaskGroupCreateModel;
use App\Application\Model\TaskGroup\Read\TaskGroupViewModel;
use App\Application\Model\TaskGroup\TaskGroupModel;
use App\Application\Policy\Task\TaskAccessPolicy;
use App\Application\Port\Outbox\OutboxWriterInterface;
use App\Application\Port\Task\TaskLockInterface;
use App\Application\Port\TaskGroup\TaskGroupRepositoryInterface;
use App\Application\Port\TaskGroup\TaskGroupTaskLinkInterface;
use App\Application\Port\Transaction\TransactionManagerInterface;

final readonly class TaskGroupCreateUseCase
{
    public function __construct(
        private TaskAccessPolicy $taskAccessPolicy,
        private TaskLockInterface $taskLock,
        private TaskGroupRepositoryInterface $taskGroupRepository,
        private TaskGroupTaskLinkInterface $taskGroupTaskLink,
        private OutboxWriterInterface $outbox,
        private TaskGroupSummaryCache $summaryCache,
        private TransactionManagerInterface $transactionManager,
    ) {
    }

    /**
     * `$taskId` is the task addressed by the route (`POST /api/tasks/{taskId}/task-groups`):
     * its absence is a missing request resource (404), not a broken payload.
     * Without it the group is composed from `taskIds` of the payload (422 on an unknown/foreign id).
     */
    public function execute(
        TaskGroupCreateModel $model,
        string $userId,
        string $accountId,
        ?string $taskId = null,
    ): TaskGroupViewModel {
        $taskFromRoute = $taskId !== null;
        $taskIds = $taskFromRoute ? [$taskId] : $model->taskIds;
        $taskGroup = TaskGroupModel::create(
            accountId: $accountId,
            name: $model->name,
            ownerId: $userId,
        );

        $savedTaskGroup = $this->transactionManager->run(
            function () use ($taskGroup, $taskIds, $taskFromRoute, $userId, $accountId): TaskGroupModel {
                // --- LOCK ---
                $tasksById = $this->taskLock->lockForKeyShareByIds($taskIds, $accountId);
                $usersByTaskId = $this->taskLock->lockUsersForKeyShareByTaskIds($taskIds, $accountId);

                // --- CHECK ---
                foreach ($taskIds as $id) {
                    if (!isset($tasksById[$id])) {
                        throw $taskFromRoute ? TaskNotFoundException::forResource($id) : TaskNotFoundException::forPayload($id);
                    }
                }

                if (!$this->taskAccessPolicy->canAccessAll($taskIds, $usersByTaskId, $userId)) {
                    throw $taskFromRoute ? UnauthorizedTaskAccessException::create() : UnauthorizedTaskAccessException::forPayload();
                }

                // --- MUTATE ---
                $saved = $this->taskGroupRepository->save($taskGroup);
                $this->taskGroupTaskLink->replace($saved->id, $taskIds);

                if ($taskIds !== []) {
                    $this->outbox->addMessage(
                        OutboxTypeEnum::TaskGroupRecalculationByGroupIdsRequested,
                        new TaskGroupRecalculationByGroupIdsRequestedEvent(
                            accountId: $accountId,
                            taskGroupIds: [$saved->id],
                        ),
                    );
                }

                return $saved;
            },
        );

        $this->summaryCache->invalidate($accountId);

        return TaskGroupViewModelMapper::fromModel($savedTaskGroup);
    }
}
