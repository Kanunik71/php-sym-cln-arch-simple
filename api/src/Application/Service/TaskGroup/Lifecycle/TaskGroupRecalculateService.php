<?php

declare(strict_types=1);

namespace App\Application\Service\TaskGroup\Lifecycle;

use App\Application\Port\TaskGroup\TaskGroupRepositoryInterface;

final readonly class TaskGroupRecalculateService
{
    public function __construct(
        private TaskGroupRepositoryInterface $taskGroupRepository,
        private TaskGroupRecalculationService $recalculationService,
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

        $this->recalculationService->recalculateByGroupIds([$taskGroupId]);

        return true;
    }
}
