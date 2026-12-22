<?php

declare(strict_types=1);

namespace App\Application\UseCase\Task\Action;

use App\Application\Port\Task\TaskLockInterface;
use App\Application\Port\Task\TaskRepositoryInterface;
use App\Application\Port\TransactionManagerInterface;
use App\Application\Service\Task\Lifecycle\TaskLifecycleService;
use App\Application\Utils\Collection\BatchUtils;
use App\Shared\Utils\JitterUtils;

final readonly class TaskUnassignUserUseCase
{
    public function __construct(
        private TaskRepositoryInterface $taskRepository,
        private TaskLockInterface $taskLock,
        private TaskLifecycleService $taskLifecycleService,
        private TransactionManagerInterface $transactionManager,
        private int $batchSize = 500,
        private int $batchJitterMs = 100,
    ) {
    }

    public function execute(string $userId): void
    {
        $cursor = BatchUtils::FIRST_CURSOR;

        while (true) {
            /** @var string|null $nextCursor */
            $nextCursor = $this->transactionManager->run(function () use ($userId, $cursor): ?string {
                $taskIds = $this->taskRepository->listParticipantTaskIdsBatch($userId, $cursor, $this->batchSize);

                if ($taskIds === []) {
                    return null;
                }

                $lockedById = $this->taskLock->lockForUpdateByIds($taskIds);
                $lastId = null;

                foreach ($taskIds as $taskId) {
                    $lastId = $taskId;
                    $lockedTask = $lockedById[$taskId] ?? null;

                    if ($lockedTask === null) {
                        continue;
                    }

                    $this->taskLifecycleService->unassignUser($lockedTask, $userId);
                }

                return $lastId;
            });

            if ($nextCursor === null) {
                return;
            }

            $cursor = $nextCursor;
            JitterUtils::pause($this->batchJitterMs);
        }
    }
}
