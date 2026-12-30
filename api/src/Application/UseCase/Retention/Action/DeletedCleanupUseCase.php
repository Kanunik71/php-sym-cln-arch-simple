<?php

declare(strict_types=1);

namespace App\Application\UseCase\Retention\Action;

use App\Application\Port\Retention\RetentionRepositoryInterface;
use App\Application\Port\Transaction\TransactionManagerInterface;
use App\Application\Service\File\Lifecycle\StoragePurgeService;
use App\Application\Utils\Collection\BatchUtils;
use App\Shared\Utils\JitterUtils;
use DateInterval;
use DateTimeImmutable;

/**
 * Physical purge of soft-deleted aggregates past the retention window:
 * accounts (with their account-scoped tree), files, tasks, task groups, assets
 * and users. Each batch is one short transaction; repeated runs are idempotent.
 */
final readonly class DeletedCleanupUseCase
{
    public function __construct(
        private RetentionRepositoryInterface $retentionRepository,
        private StoragePurgeService $storagePurgeService,
        private TransactionManagerInterface $transactionManager,
        private int $retentionDays,
        private int $batchSize = 500,
        private int $batchJitterMs = 100,
    ) {
    }

    public function execute(): int
    {
        $deletedBefore = (new DateTimeImmutable())->sub(
            new DateInterval(sprintf('P%dD', $this->retentionDays)),
        );

        $purged = $this->runPhase(
            fetchBatch: fn (string $cursor): array => $this->retentionRepository->listExpiredAccountIds(
                $cursor,
                $this->batchSize,
                $deletedBefore,
            ),
            purgeBatch: function (array $accountIds): int {
                $purged = 0;
                $storageKeys = [];

                foreach ($accountIds as $accountId) {
                    $result = $this->retentionRepository->purgeAccount($accountId);
                    $purged += $result->purged;
                    $storageKeys = [...$storageKeys, ...$result->storageKeys];
                }

                $this->storagePurgeService->queueStoragePurge($storageKeys);

                return $purged;
            },
        );

        $purged += $this->runPhase(
            fetchBatch: fn (string $cursor): array => $this->retentionRepository->listExpiredFileIds(
                $cursor,
                $this->batchSize,
                $deletedBefore,
            ),
            purgeBatch: function (array $fileIds): int {
                $result = $this->retentionRepository->purgeFiles($fileIds);
                $this->storagePurgeService->queueStoragePurge($result->storageKeys);

                return $result->purged;
            },
        );

        $purged += $this->runPhase(
            fetchBatch: fn (string $cursor): array => $this->retentionRepository->listExpiredTaskIds(
                $cursor,
                $this->batchSize,
                $deletedBefore,
            ),
            purgeBatch: function (array $taskIds): int {
                $result = $this->retentionRepository->purgeTasks($taskIds);
                $this->storagePurgeService->queueStoragePurge($result->storageKeys);

                return $result->purged;
            },
        );

        $purged += $this->runPhase(
            fetchBatch: fn (string $cursor): array => $this->retentionRepository->listExpiredTaskGroupIds(
                $cursor,
                $this->batchSize,
                $deletedBefore,
            ),
            purgeBatch: function (array $taskGroupIds): int {
                $result = $this->retentionRepository->purgeTaskGroups($taskGroupIds);
                $this->storagePurgeService->queueStoragePurge($result->storageKeys);

                return $result->purged;
            },
        );

        $purged += $this->runPhase(
            fetchBatch: fn (string $cursor): array => $this->retentionRepository->listExpiredAssetIds(
                $cursor,
                $this->batchSize,
                $deletedBefore,
            ),
            purgeBatch: function (array $assetIds): int {
                $result = $this->retentionRepository->purgeAssets($assetIds);
                $this->storagePurgeService->queueStoragePurge($result->storageKeys);

                return $result->purged;
            },
        );

        $purged += $this->runPhase(
            fetchBatch: fn (string $cursor): array => $this->retentionRepository->listExpiredUserIds(
                $cursor,
                $this->batchSize,
                $deletedBefore,
            ),
            purgeBatch: function (array $userIds): int {
                $result = $this->retentionRepository->purgeUsers($userIds);
                $this->storagePurgeService->queueStoragePurge($result->storageKeys);

                return $result->purged;
            },
        );

        return $purged;
    }

    /**
     * @param callable(string): list<string> $fetchBatch
     * @param callable(list<string>): int    $purgeBatch must write outbox intents inside the batch transaction
     */
    private function runPhase(callable $fetchBatch, callable $purgeBatch): int
    {
        $purged = 0;

        BatchUtils::stream(
            fetch: $fetchBatch,
            cursorOf: static fn (array $batch): string => BatchUtils::last($batch),
            handle: function (array $batch) use (&$purged, $purgeBatch): void {
                $purged += $this->transactionManager->run(
                    fn (): int => $purgeBatch($batch),
                );

                JitterUtils::pause($this->batchJitterMs);
            },
        );

        return $purged;
    }
}
