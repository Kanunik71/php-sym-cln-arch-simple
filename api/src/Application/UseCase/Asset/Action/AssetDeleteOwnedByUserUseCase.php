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
        BatchUtils::stream(
            fetch: fn (string $cursor): array => $this->assetRepository->listOwnedIdsBatch(
                $userId,
                $cursor,
                $this->batchSize,
            ),
            cursorOf: static fn (array $batch): string => BatchUtils::last($batch),
            handle: function (array $batch): void {
                $this->transactionManager->run(function () use ($batch): void {
                    $this->assetLifecycleService->deleteBatch($batch);
                });
                JitterUtils::pause($this->batchJitterMs);
            },
        );
    }
}
