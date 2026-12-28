<?php

declare(strict_types=1);

namespace App\Application\UseCase\Asset\Action;

use App\Application\Exception\Asset\AssetNotFoundException;
use App\Application\Exception\Asset\UnauthorizedAssetAccessException;
use App\Application\Exception\Task\TaskNotFoundException;
use App\Application\Exception\Task\UnauthorizedTaskAccessException;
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

    public function execute(string $userId, string $accountId, string $taskId, string $assetId): void
    {
        $this->taskRepository->findById($taskId, $accountId)
            ?? throw TaskNotFoundException::forResource($taskId);

        if (!$this->taskAccessPolicy->canAccess(
            $this->taskRepository->listUsersByTaskIds([$taskId])[$taskId] ?? [],
            $userId,
        )) {
            throw UnauthorizedTaskAccessException::create();
        }

        $asset = $this->assetRepository->findById($assetId, $accountId)
            ?? throw AssetNotFoundException::forResource($assetId);
        if (!$this->assetAccessPolicy->canAccess($asset->ownerId, $userId)) {
            throw UnauthorizedAssetAccessException::create();
        }

        $this->transactionManager->run(
            function () use ($asset, $taskId): void {
                $this->assetTaskLink->attach($asset->id, $taskId);
            },
        );
    }
}
