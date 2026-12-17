<?php

declare(strict_types=1);

namespace App\Application\UseCase\Asset\Action;

use App\Application\Exception\Asset\AssetNotFoundException;
use App\Application\Model\Asset\Read\AssetViewModel;
use App\Application\Policy\Asset\AssetAccessPolicy;
use App\Application\Policy\Task\TaskAccessPolicy;
use App\Application\Port\Asset\AssetRepositoryInterface;
use App\Application\Port\Asset\AssetTaskLinkInterface;
use App\Application\Port\Task\TaskRepositoryInterface;
use App\Application\Port\TransactionManagerInterface;

final readonly class AssetAttachToTaskUseCase
{
    public function __construct(
        private AssetAccessPolicy $assetAccessPolicy,
        private TaskAccessPolicy $taskAccessPolicy,
        private TaskRepositoryInterface $taskRepository,
        private AssetRepositoryInterface $assetRepository,
        private AssetTaskLinkInterface $assetTaskLink,
        private TransactionManagerInterface $transactionManager,
    ) {
    }

    public function execute(string $userId, string $taskId, string $assetId): AssetViewModel
    {
        $this->transactionManager->run(
            function () use ($userId, $taskId, $assetId): void {
                // --- LOCK ---
                $tasksById = $this->taskRepository->lockForKeyShareByIds([$taskId]);
                $usersByTaskId = $this->taskRepository->lockUsersForKeyShareByTaskIds([$taskId]);
                $asset = $this->assetRepository->lockForKeyShareByIds([$assetId])[$assetId]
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

                // --- MUTATE ---
                $this->assetTaskLink->attach($asset->id, $taskId);
            },
        );

        return $this->assetRepository->findView($assetId)
            ?? throw AssetNotFoundException::afterGet($assetId);
    }
}
