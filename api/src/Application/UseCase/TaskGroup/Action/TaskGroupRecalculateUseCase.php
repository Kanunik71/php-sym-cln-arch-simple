<?php

declare(strict_types=1);

namespace App\Application\UseCase\TaskGroup\Action;

use App\Application\Port\TaskGroup\TaskGroupRepositoryInterface;

final readonly class TaskGroupRecalculateUseCase
{
    public function __construct(
        private TaskGroupRepositoryInterface $taskGroupRepository,
        private TaskGroupRecalculationUseCase $recalculationUseCase,
    ) {
    }

    /**
     * Job/CLI step: a missing group means there is nothing to recalculate, not a
     * client error, so the caller (Console) reports it as `FAILURE`.
     */
    public function execute(string $taskGroupId): bool
    {
        if ($this->taskGroupRepository->findById($taskGroupId) === null) {
            return false;
        }

        $this->recalculationUseCase->recalculateByGroupIds([$taskGroupId]);

        return true;
    }
}
