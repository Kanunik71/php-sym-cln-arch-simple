<?php

declare(strict_types=1);

namespace App\Application\UseCase\TaskGroup\Action;

use App\Application\Port\TaskGroup\TaskGroupRepositoryInterface;
use App\Application\Port\TransactionManagerInterface;
use App\Application\Service\TaskGroup\Lifecycle\TaskGroupLifecycleService;
use App\Application\Utils\Collection\BatchUtils;
use App\Shared\Utils\JitterUtils;

final readonly class TaskGroupDeleteOwnedByUserUseCase
{
    public function __construct(
        private TaskGroupRepositoryInterface $taskGroupRepository,
        private TaskGroupLifecycleService $taskGroupLifecycleService,
        private TransactionManagerInterface $transactionManager,
        private int $batchSize = 500,
        private int $batchJitterMs = 100,
    ) {
    }

    public function execute(string $userId): void
    {
        BatchUtils::stream(
            fetch: fn (string $cursor): array => $this->taskGroupRepository->listByOwnerIdBatch(
                $userId,
                $cursor,
                $this->batchSize,
            ),
            cursorOf: static fn (array $batch): string => BatchUtils::last($batch)->id,
            handle: function (array $batch): void {
                $this->transactionManager->run(function () use ($batch): void {
                    foreach ($batch as $taskGroup) {
                        $this->taskGroupLifecycleService->delete($taskGroup);
                    }
                });
                JitterUtils::pause($this->batchJitterMs);
            },
        );
    }
}
