<?php

declare(strict_types=1);

namespace App\Application\UseCase\Asset\Action;

use App\Application\Exception\Asset\AssetNotFoundException;
use App\Application\Policy\Asset\AssetAccessPolicy;
use App\Application\Policy\Task\TaskAccessPolicy;
use App\Application\Port\Asset\AssetLockInterface;
use App\Application\Port\Asset\AssetTaskLinkInterface;
use App\Application\Port\Task\TaskLockInterface;
use App\Application\Port\TransactionManagerInterface;
use App\Application\Service\Asset\Lifecycle\AssetLifecycleService;

final readonly class AssetDetachFromTaskUseCase
{
    public function __construct(
        private AssetAccessPolicy $assetAccessPolicy,
        private TaskAccessPolicy $taskAccessPolicy,
        private TaskLockInterface $taskLock,
        private AssetLockInterface $assetLock,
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
                $tasksById = $this->taskLock->lockForKeyShareByIds([$taskId]);
                $usersByTaskId = $this->taskLock->lockUsersForKeyShareByTaskIds([$taskId]);
                $asset = $this->assetLock->lockForUpdateByIds([$assetId])[$assetId]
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
                if (!$this->assetTaskLink->hasOtherTaskLink($asset->id, $taskId)) {
                    $this->assetLifecycleService->delete($asset);

                    return;
                }

                $this->assetTaskLink->detach($asset->id, $taskId);
            },
        );
    }
}
