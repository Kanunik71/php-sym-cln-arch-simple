<?php

declare(strict_types=1);

namespace App\Application\Service\TaskGroup\Action;

use App\Application\Port\TaskGroup\TaskGroupRepositoryInterface;
use App\Application\Port\TransactionManagerInterface;
use App\Application\Service\TaskGroup\Lifecycle\TaskGroupLifecycleService;
use App\Application\Utils\Collection\BatchUtils;
use App\Shared\Utils\JitterUtils;

final readonly class TaskGroupDeleteOwnedByUserService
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
        $cursor = BatchUtils::FIRST_CURSOR;

        while (true) {
            /** @var string|null $nextCursor */
            $nextCursor = $this->transactionManager->run(function () use ($userId, $cursor): ?string {
                $taskGroups = $this->taskGroupRepository->listByOwnerIdBatch($userId, $cursor, $this->batchSize);

                if ($taskGroups === []) {
                    return null;
                }

                $lastId = null;

                foreach ($taskGroups as $taskGroup) {
                    $lastId = $taskGroup->id;
                    $this->taskGroupLifecycleService->delete($taskGroup);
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
