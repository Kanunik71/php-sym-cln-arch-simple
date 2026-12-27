<?php

declare(strict_types=1);

namespace App\Application\UseCase\TaskGroup\Action;

use App\Application\Enum\Outbox\OutboxTypeEnum;
use App\Application\Event\TaskGroup\TaskGroupRecalculationByGroupIdsRequestedEvent;
use App\Application\Port\Outbox\OutboxWriterInterface;
use App\Application\Port\TaskGroup\TaskGroupTaskLinkInterface;
use App\Application\Port\TransactionManagerInterface;
use App\Application\Utils\Collection\BatchUtils;
use App\Shared\Utils\JitterUtils;

/**
 * Repairs orphaned task-group links in short batches: removes task_group_task
 * rows whose group or task is missing and queues recalculation of the
 * affected groups.
 */
final readonly class TaskGroupCleanupOrphansUseCase
{
    public function __construct(
        private TaskGroupTaskLinkInterface $taskGroupTaskLink,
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
                $groupIds = $this->taskGroupTaskLink->deleteOrphanedBatch($this->batchSize);
                $uniqueIds = array_values(array_unique($groupIds));

                if ($uniqueIds !== []) {
                    $this->outbox->addMessage(
                        OutboxTypeEnum::TaskGroupRecalculationByGroupIdsRequested,
                        new TaskGroupRecalculationByGroupIdsRequestedEvent(taskGroupIds: $uniqueIds),
                    );
                }

                return count($groupIds);
            });

            if ($count > 0) {
                JitterUtils::pause($this->batchJitterMs);
            }

            return $count;
        });
    }
}
