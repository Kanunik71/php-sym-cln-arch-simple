<?php

declare(strict_types=1);

namespace App\Application\UseCase\Asset\Action;

use App\Application\Port\Asset\AssetRepositoryInterface;
use App\Application\Port\TransactionManagerInterface;
use App\Application\Service\Asset\Lifecycle\AssetLifecycleService;
use App\Application\Utils\Collection\BatchUtils;
use App\Shared\Utils\JitterUtils;

final readonly class AssetDeleteOwnedByUserUseCase
{
    public function __construct(
        private AssetRepositoryInterface $assetRepository,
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

                $lastId = null;

                foreach ($assets as $asset) {
                    $lastId = $asset->id;
                    $this->assetLifecycleService->deleteRecords($asset);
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
