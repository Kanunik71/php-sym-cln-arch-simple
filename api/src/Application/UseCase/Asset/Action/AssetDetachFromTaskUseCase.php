<?php

declare(strict_types=1);

namespace App\Application\UseCase\Asset\Action;

use App\Application\Exception\Asset\AssetNotFoundException;
use App\Application\Policy\Asset\AssetAccessPolicy;
use App\Application\Policy\Task\TaskAccessPolicy;
use App\Application\Port\Asset\AssetRepositoryInterface;
use App\Application\Port\Asset\AssetTaskLinkInterface;
use App\Application\Port\Task\TaskRepositoryInterface;
use App\Application\Port\TransactionManagerInterface;
use App\Application\Service\Asset\Lifecycle\AssetLifecycleService;

final readonly class AssetDetachFromTaskUseCase
{
    public function __construct(
        private AssetAccessPolicy $assetAccessPolicy,
        private TaskAccessPolicy $taskAccessPolicy,
        private TaskRepositoryInterface $taskRepository,
        private AssetRepositoryInterface $assetRepository,
        private AssetTaskLinkInterface $assetTaskLink,
        private AssetLifecycleService $assetLifecycleService,
        private TransactionManagerInterface $transactionManager,
    ) {
    }

    public function execute(string $userId, string $taskId, string $assetId): void
    {
        $this->transactionManager->run(
            function () use ($userId, $taskId, $assetId): void {
                // --- LOCK ---
                $tasksById = $this->taskRepository->lockForKeyShareByIds([$taskId]);
                $usersByTaskId = $this->taskRepository->lockUsersForKeyShareByTaskIds([$taskId]);
                $asset = $this->assetRepository->lockForUpdateByIds([$assetId])[$assetId]
                    ?? throw AssetNotFoundException::forResource($assetId);

                // --- CHECK ---
                $this->taskAccessPolicy->assertTasksAccessible(
                    [$taskId],
                    $tasksById,
                    $usersByTaskId,
                    $taskId,
                    $userId,
                );
                $this->assetAccessPolicy->assertUserCanAccess($asset, $userId);
                $this->assetAccessPolicy->assertBelongsToTask(
                    $this->assetTaskLink->belongsToTask($asset->id, $taskId),
                );

                // --- MUTATE ---
                $taskIds = $this->assetTaskLink->listTaskIds($asset->id);

                if (count($taskIds) === 1) {
                    $this->assetLifecycleService->deleteRecords($asset);

                    return;
                }

                $this->assetTaskLink->detach($asset->id, $taskId);
            },
        );
    }
}
