<?php

declare(strict_types=1);

namespace App\Application\UseCase\Task\Action;

use App\Application\Port\Task\TaskRepositoryInterface;
use App\Application\Port\Transaction\TransactionManagerInterface;
use App\Application\Utils\Collection\BatchUtils;
use App\Shared\Utils\JitterUtils;

/**
 * Repairs orphaned task rows in short batches: removes task_users rows whose
 * task is missing and clears parent_id of tasks whose parent task is missing.
 */
final readonly class TaskCleanupOrphansUseCase
{
    public function __construct(
        private TaskRepositoryInterface $taskRepository,
        private TransactionManagerInterface $transactionManager,
        private int $batchSize = 500,
        private int $batchJitterMs = 100,
    ) {
    }

    public function execute(): int
    {
        $repaired = $this->drain(
            fn (): int => $this->taskRepository->deleteOrphanedTaskUsersBatch($this->batchSize),
        );

        return $repaired + $this->drain(
            fn (): int => $this->taskRepository->clearOrphanedTaskParentsBatch($this->batchSize),
        );
    }

    /**
     * @param callable(): int $batch
     */
    private function drain(callable $batch): int
    {
        return BatchUtils::drain(function () use ($batch): int {
            $count = $this->transactionManager->run($batch);

            if ($count > 0) {
                JitterUtils::pause($this->batchJitterMs);
            }

            return $count;
        });
    }
}
