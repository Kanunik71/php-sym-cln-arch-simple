<?php

declare(strict_types=1);

namespace App\Application\UseCase\TaskGroup\Action;

use App\Application\Enum\Outbox\OutboxTypeEnum;
use App\Application\Event\TaskGroup\TaskGroupRecalculationByGroupIdsRequestedEvent;
use App\Application\Port\Outbox\OutboxWriterInterface;
use App\Application\Port\TaskGroup\TaskGroupRepositoryInterface;
use App\Application\Port\TaskGroup\TaskGroupTaskLinkInterface;
use App\Application\Port\Transaction\TransactionManagerInterface;
use App\Application\Utils\Collection\BatchUtils;
use App\Shared\Utils\ArrayUtils;
use App\Shared\Utils\JitterUtils;

/**
 * Repairs orphaned task-group links in short batches: removes task_group_task
 * rows whose group or task is missing (or soft-deleted) and queues
 * recalculation of the affected groups grouped by account.
 */
final readonly class TaskGroupCleanupOrphansUseCase
{
    public function __construct(
        private TaskGroupTaskLinkInterface $taskGroupTaskLink,
        private TaskGroupRepositoryInterface $taskGroupRepository,
        private OutboxWriterInterface $outbox,
        private TransactionManagerInterface $transactionManager,
        private int $batchSize = 500,
        private int $batchJitterMs = 100,
    ) {
    }

    public function execute(): int
    {
        return BatchUtils::drain(function (): int {
            $count = $this->transactionManager->run(function (): int {
                $deletedGroupIds = $this->taskGroupTaskLink->deleteOrphanedBatch($this->batchSize);
                $groupIds = ArrayUtils::uniquePreservingOrder($deletedGroupIds);

                if ($groupIds !== []) {
                    $accountIdsByGroupId = $this->taskGroupRepository->listAccountIdsByGroupIds($groupIds);
                    $groupIdsByAccountId = [];

                    foreach ($accountIdsByGroupId as $groupId => $accountId) {
                        $groupIdsByAccountId[$accountId][] = $groupId;
                    }

                    foreach ($groupIdsByAccountId as $accountId => $accountGroupIds) {
                        $this->outbox->addMessage(
                            OutboxTypeEnum::TaskGroupRecalculationByGroupIdsRequested,
                            new TaskGroupRecalculationByGroupIdsRequestedEvent(
                                accountId: $accountId,
                                taskGroupIds: $accountGroupIds,
                            ),
                        );
                    }
                }

                return count($deletedGroupIds);
            });

            if ($count > 0) {
                JitterUtils::pause($this->batchJitterMs);
            }

            return $count;
        });
    }
}
