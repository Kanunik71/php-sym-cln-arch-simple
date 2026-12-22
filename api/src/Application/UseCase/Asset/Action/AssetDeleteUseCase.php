<?php

declare(strict_types=1);

namespace App\Application\UseCase\Asset\Action;

use App\Application\Exception\Asset\AssetNotFoundException;
use App\Application\Policy\Asset\AssetAccessPolicy;
use App\Application\Port\Asset\AssetLockInterface;
use App\Application\Port\Asset\AssetRepositoryInterface;
use App\Application\Port\TransactionManagerInterface;
use App\Application\Service\Asset\Lifecycle\AssetLifecycleService;

final readonly class AssetDeleteUseCase
{
    public function __construct(
        private AssetAccessPolicy $assetAccessPolicy,
        private AssetRepositoryInterface $assetRepository,
        private AssetLockInterface $assetLock,
        private AssetLifecycleService $assetLifecycleService,
        private TransactionManagerInterface $transactionManager,
    ) {
    }

    public function execute(string $userId, string $assetId): void
    {
        $asset = $this->assetRepository->findById($assetId) ?? throw AssetNotFoundException::forResource($assetId);

        $this->assetAccessPolicy->assertUserCanAccess($asset, $userId);

        $this->transactionManager->run(
            function () use ($assetId): void {
                // --- LOCK ---
                $locked = $this->assetLock->lockForUpdateByIds([$assetId])[$assetId]
                    ?? throw AssetNotFoundException::forResource($assetId);

                // --- MUTATE ---
                $this->assetLifecycleService->delete($locked);
            },
        );
    }
}
