<?php

declare(strict_types=1);

namespace App\Application\UseCase\Asset\Action;

use App\Application\Exception\Asset\AssetNotFoundException;
use App\Application\Exception\Task\TaskNotFoundException;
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

    public function execute(string $userId, string $taskId, string $assetId): void
    {
        $this->taskRepository->findById($taskId)
            ?? throw TaskNotFoundException::forResource($taskId);

        $this->taskAccessPolicy->assertUserCanAccess(
            $this->taskRepository->listUsersByTaskIds([$taskId])[$taskId] ?? [],
            $userId,
        );

        $asset = $this->assetRepository->findById($assetId)
            ?? throw AssetNotFoundException::forResource($assetId);
        $this->assetAccessPolicy->assertUserCanAccess($asset, $userId);

        $this->transactionManager->run(
            function () use ($asset, $taskId): void {
                $this->assetTaskLink->attach($asset->id, $taskId);
            },
        );
    }
}
