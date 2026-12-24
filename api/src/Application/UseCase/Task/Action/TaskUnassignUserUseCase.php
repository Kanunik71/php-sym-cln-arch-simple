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
        BatchUtils::stream(
            fetch: fn (string $cursor): array => $this->taskRepository->listParticipantTaskIdsBatch(
                $userId,
                $cursor,
                $this->batchSize,
            ),
            cursorOf: static fn (array $batch): string => BatchUtils::last($batch),
            handle: function (array $batch) use ($userId): void {
                $this->transactionManager->run(function () use ($batch, $userId): void {
                    $lockedById = $this->taskLock->lockForUpdateByIds($batch);

                    foreach ($batch as $taskId) {
                        $lockedTask = $lockedById[$taskId] ?? null;

                        if ($lockedTask === null) {
                            continue;
                        }

                        $this->taskLifecycleService->unassignUser($lockedTask, $userId);
                    }
                });
                JitterUtils::pause($this->batchJitterMs);
            },
        );
    }
}
