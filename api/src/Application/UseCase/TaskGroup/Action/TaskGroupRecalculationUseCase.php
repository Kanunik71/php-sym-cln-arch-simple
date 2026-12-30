<?php

declare(strict_types=1);

namespace App\Application\UseCase\TaskGroup\Action;

use App\Application\Cache\TaskGroup\TaskGroupSummaryCache;
use App\Application\Enum\TaskGroup\TaskGroupStatusEnum;
use App\Application\Model\TaskGroup\TaskGroupMembershipFactsModel;
use App\Application\Model\TaskGroup\TaskGroupModel;
use App\Application\Port\TaskGroup\TaskGroupRepositoryInterface;
use App\Application\Port\Transaction\TransactionManagerInterface;
use App\Application\Utils\Collection\BatchUtils;
use App\Application\Utils\Collection\CollectionUtils;

final readonly class TaskGroupRecalculationUseCase
{
    public function __construct(
        private TaskGroupRepositoryInterface $taskGroupRepository,
        private TaskGroupSummaryCache $summaryCache,
        private TransactionManagerInterface $transactionManager,
        private int $batchSize = BatchUtils::DEFAULT_SIZE,
    ) {
    }

    /**
     * @param callable(): void|null $onBatch called before each batch so the caller can extend the lock
     */
    public function recalculateByTaskId(
        string $taskId,
        string $accountId,
        ?callable $onBatch = null,
    ): void {
        $taskGroups = $this->taskGroupRepository->listByTaskId($taskId, $accountId);

        BatchUtils::each(
            $taskGroups,
            function (array $chunk) use ($onBatch, $accountId): void {
                if ($onBatch !== null) {
                    $onBatch();
                }

                $this->recalculateGroups($chunk, $accountId);
            },
            $this->batchSize,
        );
    }

    /**
     * @param list<string>          $taskGroupIds
     * @param callable(): void|null $onBatch      called before each batch so the caller can extend the lock
     */
    public function recalculateByGroupIds(
        array $taskGroupIds,
        string $accountId,
        ?callable $onBatch = null,
    ): void {
        BatchUtils::each(
            $taskGroupIds,
            function (array $chunk) use ($onBatch, $accountId): void {
                if ($onBatch !== null) {
                    $onBatch();
                }

                $this->recalculateGroups(
                    $this->taskGroupRepository->listByIds($chunk, $accountId),
                    $accountId,
                );
            },
            $this->batchSize,
        );
    }

    /**
     * @param list<TaskGroupModel> $taskGroups
     */
    private function recalculateGroups(array $taskGroups, string $accountId): void
    {
        if ($taskGroups === []) {
            $this->summaryCache->invalidate($accountId);

            return;
        }

        $factsByGroupId = $this->taskGroupRepository->listMembershipFactsByIds(
            CollectionUtils::ids($taskGroups),
            $accountId,
        );

        $this->transactionManager->run(
            function () use ($taskGroups, $factsByGroupId): void {
                foreach ($taskGroups as $taskGroup) {
                    $facts = $factsByGroupId[$taskGroup->id]
                        ?? new TaskGroupMembershipFactsModel(taskCount: 0, hasNonTerminalTask: false);

                    $updated = self::recalculated($taskGroup, $facts);
                    if ($updated === null) {
                        continue;
                    }

                    $this->taskGroupRepository->save($updated);
                }
            },
        );

        // Task status counters of the summary are derived from the tasks
        // themselves, so the cached summary is dropped for every processed
        // group — not only for the ones whose status has changed.
        $this->summaryCache->invalidate($accountId);
    }

    /**
     * @return TaskGroupModel|null null when status unchanged
     */
    public static function recalculated(TaskGroupModel $taskGroup, TaskGroupMembershipFactsModel $facts): ?TaskGroupModel
    {
        $newStatus = self::statusFromMembership($facts->taskCount, $facts->hasNonTerminalTask);

        if ($taskGroup->status === $newStatus) {
            return null;
        }

        return $taskGroup->withStatus($newStatus);
    }

    public static function statusFromMembership(int $taskCount, bool $hasNonTerminalTask): TaskGroupStatusEnum
    {
        if ($taskCount === 0) {
            return TaskGroupStatusEnum::Initial;
        }

        if ($hasNonTerminalTask) {
            return TaskGroupStatusEnum::InProgress;
        }

        return TaskGroupStatusEnum::Completed;
    }
}
