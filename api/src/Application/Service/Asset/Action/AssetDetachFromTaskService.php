<?php

declare(strict_types=1);

namespace App\Application\Service\Asset\Action;

use App\Application\Exception\Asset\AssetNotFoundException;
use App\Application\Exception\Task\TaskNotFoundException;
use App\Application\Policy\Asset\AssetAccessPolicy;
use App\Application\Policy\Task\TaskAccessPolicy;
use App\Application\Port\Asset\AssetRepositoryInterface;
use App\Application\Port\Asset\AssetTaskLinkInterface;
use App\Application\Port\Task\TaskRepositoryInterface;
use App\Application\Port\TransactionManagerInterface;
use App\Application\Service\Asset\Lifecycle\AssetLifecycleService;

final readonly class AssetDetachFromTaskService
{
    public function __construct(
        private TaskAccessPolicy $taskAccessPolicy,
        private AssetAccessPolicy $assetAccessPolicy,
        private TaskRepositoryInterface $taskRepository,
        private AssetRepositoryInterface $assetRepository,
        private AssetTaskLinkInterface $assetTaskLink,
        private AssetLifecycleService $assetLifecycleService,
        private TransactionManagerInterface $transactionManager,
    ) {
    }

    public function execute(string $userId, string $taskId, string $assetId): void
    {
        $task = $this->taskRepository->findById($taskId) ?? throw TaskNotFoundException::forResource($taskId);

        $this->taskAccessPolicy->assertUserCanAccess($this->taskRepository->listUsers($task->id), $userId);

        $asset = $this->assetRepository->findById($assetId) ?? throw AssetNotFoundException::forResource($assetId);

        $this->assetAccessPolicy->assertUserCanAccess($asset, $userId);

        $this->assetAccessPolicy->assertBelongsToTask(
            $this->assetTaskLink->belongsToTask($asset->id, $taskId),
        );

        $taskIds = $this->assetTaskLink->listTaskIds($asset->id);

        $storageKeys = $this->transactionManager->run(
            function () use ($asset, $taskId, $taskIds): array {
                if (count($taskIds) === 1) {
                    return $this->assetLifecycleService->deleteRecords($asset);
                }

                $this->assetTaskLink->detach($asset->id, $taskId);

                return [];
            },
        );

        $this->assetLifecycleService->purgeStorage($storageKeys);
    }
}
