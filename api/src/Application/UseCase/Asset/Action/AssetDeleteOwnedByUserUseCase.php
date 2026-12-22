<?php

declare(strict_types=1);

namespace App\Application\UseCase\Asset\Action;

use App\Application\Port\Asset\AssetLockInterface;
use App\Application\Port\Asset\AssetRepositoryInterface;
use App\Application\Port\TransactionManagerInterface;
use App\Application\Service\Asset\Lifecycle\AssetLifecycleService;
use App\Application\Utils\Collection\BatchUtils;
use App\Shared\Utils\JitterUtils;

final readonly class AssetDeleteOwnedByUserUseCase
{
    public function __construct(
        private AssetRepositoryInterface $assetRepository,
        private AssetLockInterface $assetLock,
        private AssetLifecycleService $assetLifecycleService,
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
                $assets = $this->assetRepository->listByOwnerIdBatch($userId, $cursor, $this->batchSize);

                if ($assets === []) {
                    return null;
                }

                $assetIds = array_map(static fn ($asset): string => $asset->id, $assets);
                $lockedById = $this->assetLock->lockForUpdateByIds($assetIds);
                $lastId = null;

                foreach ($assetIds as $assetId) {
                    $lastId = $assetId;
                    $lockedAsset = $lockedById[$assetId] ?? null;

                    if ($lockedAsset === null) {
                        continue;
                    }

                    $this->assetLifecycleService->delete($lockedAsset);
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
