<?php

declare(strict_types=1);

namespace App\Application\UseCase\Asset\Action;

use App\Application\Exception\Asset\AssetNotFoundException;
use App\Application\Exception\Asset\UnauthorizedAssetAccessException;
use App\Application\Policy\Asset\AssetAccessPolicy;
use App\Application\Port\Asset\AssetRepositoryInterface;
use App\Application\Port\Asset\AssetTaskLinkInterface;
use App\Application\Port\Transaction\TransactionManagerInterface;

final readonly class AssetDetachFromTaskUseCase
{
    public function __construct(
        private AssetAccessPolicy $assetAccessPolicy,
        private AssetRepositoryInterface $assetRepository,
        private AssetTaskLinkInterface $assetTaskLink,
        private TransactionManagerInterface $transactionManager,
    ) {
    }

    public function execute(string $userId, string $accountId, string $taskId, string $assetId): void
    {
        $asset = $this->assetRepository->findById($assetId, $accountId)
            ?? throw AssetNotFoundException::forResource($assetId);
        if (!$this->assetAccessPolicy->canAccess($asset->ownerId, $userId)) {
            throw UnauthorizedAssetAccessException::create();
        }

        // The task is intentionally not checked: a missing/foreign task is a no-op detach.
        $this->transactionManager->run(function () use ($taskId, $assetId): void {
            $this->assetTaskLink->detach($assetId, $taskId);
        });
    }
}
