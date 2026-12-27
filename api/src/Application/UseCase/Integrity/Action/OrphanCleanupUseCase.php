<?php

declare(strict_types=1);

namespace App\Application\UseCase\Integrity\Action;

use App\Application\Enum\Outbox\OutboxTypeEnum;
use App\Application\Event\File\FileDetachedEvent;
use App\Application\Event\File\StoragePurgeEvent;
use App\Application\Event\TaskGroup\TaskGroupRecalculationByGroupIdsRequestedEvent;
use App\Application\Model\File\FileUploadCleanupItemModel;
use App\Application\Model\Integrity\Read\OrphanCleanupResultModel;
use App\Application\Model\Outbox\OutboxMessageModel;
use App\Application\Port\Integrity\OrphanCleanupRepositoryInterface;
use App\Application\Port\Outbox\OutboxWriterInterface;
use App\Application\Port\TransactionManagerInterface;
use App\Application\Service\File\Lifecycle\FileUploadPurgeKeyService;
use App\Application\UseCase\Asset\Action\AssetDeleteOwnedByUserUseCase;
use App\Application\UseCase\File\Action\FileDeleteOwnedByUserUseCase;
use App\Application\UseCase\Task\Action\TaskDeleteOwnedByUserUseCase;
use App\Application\UseCase\TaskGroup\Action\TaskGroupDeleteOwnedByUserUseCase;
use App\Application\Utils\Collection\BatchUtils;
use App\Shared\Utils\JitterUtils;

/**
 * Background reconciliation of rows referencing missing parent rows. Owned
 * aggregates of a missing user are deleted by the domain use cases; the rest
 * are link/reference repairs in short batches with outbox side effects.
 */
final readonly class OrphanCleanupUseCase
{
    public function __construct(
        private OrphanCleanupRepositoryInterface $orphanCleanupRepository,
        private TaskDeleteOwnedByUserUseCase $taskDeleteOwnedByUserUseCase,
        private AssetDeleteOwnedByUserUseCase $assetDeleteOwnedByUserUseCase,
        private FileDeleteOwnedByUserUseCase $fileDeleteOwnedByUserUseCase,
        private TaskGroupDeleteOwnedByUserUseCase $taskGroupDeleteOwnedByUserUseCase,
        private OutboxWriterInterface $outbox,
        private FileUploadPurgeKeyService $purgeKeyService,
        private TransactionManagerInterface $transactionManager,
        private int $batchSize = 500,
        private int $batchJitterMs = 100,
    ) {
    }

    public function execute(): OrphanCleanupResultModel
    {
        $repaired = $this->cleanupMissingOwners();

        $repaired += $this->drainCount(
            fn (int $limit): int => $this->orphanCleanupRepository->deleteOrphanedAssetTaskBatch($limit),
        );
        $repaired += $this->drainCount(
            fn (int $limit): int => $this->orphanCleanupRepository->deleteOrphanedTaskUsersBatch($limit),
        );
        $repaired += $this->drainCount(
            fn (int $limit): int => $this->orphanCleanupRepository->deleteOrphanedRefreshTokensBatch($limit),
        );
        $repaired += $this->drainCount(
            fn (int $limit): int => $this->orphanCleanupRepository->deleteOrphanedNotificationPreferencesBatch($limit),
        );
        $repaired += $this->drainCount(
            fn (int $limit): int => $this->orphanCleanupRepository->clearOrphanedTaskParentsBatch($limit),
        );
        $repaired += $this->drainCount(
            fn (int $limit): int => $this->orphanCleanupRepository->clearOrphanedUserAvatarsBatch($limit),
        );
        $repaired += $this->drainFileDetached();
        $repaired += $this->drainTaskGroupRecalculation();
        $repaired += $this->drainFileUploads();

        return new OrphanCleanupResultModel($repaired);
    }

    private function cleanupMissingOwners(): int
    {
        $repaired = 0;

        BatchUtils::stream(
            fetch: fn (string $cursor): array => $this->orphanCleanupRepository->listMissingOwnerIdsBatch(
                $cursor,
                $this->batchSize,
            ),
            cursorOf: static fn (array $batch): string => BatchUtils::last($batch),
            handle: function (array $batch) use (&$repaired): void {
                foreach ($batch as $ownerId) {
                    $this->taskDeleteOwnedByUserUseCase->execute($ownerId);
                    $this->assetDeleteOwnedByUserUseCase->execute($ownerId);
                    $this->fileDeleteOwnedByUserUseCase->execute($ownerId);
                    $this->taskGroupDeleteOwnedByUserUseCase->execute($ownerId);
                    ++$repaired;
                }

                JitterUtils::pause($this->batchJitterMs);
            },
        );

        return $repaired;
    }

    /**
     * @param callable(int): int $batch
     */
    private function drainCount(callable $batch): int
    {
        return BatchUtils::drain(function () use ($batch): int {
            $count = $this->transactionManager->run(fn (): int => $batch($this->batchSize));

            if ($count > 0) {
                JitterUtils::pause($this->batchJitterMs);
            }

            return $count;
        });
    }

    private function drainFileDetached(): int
    {
        return BatchUtils::drain(function (): int {
            $count = $this->transactionManager->run(function (): int {
                $fileIds = $this->orphanCleanupRepository->deleteOrphanedAssetFilesBatch($this->batchSize);
                $uniqueIds = array_values(array_unique($fileIds));

                if ($uniqueIds !== []) {
                    $this->outbox->addMessages(array_map(
                        static fn (string $fileId): OutboxMessageModel => new OutboxMessageModel(
                            OutboxTypeEnum::FileDetached,
                            new FileDetachedEvent(fileId: $fileId),
                        ),
                        $uniqueIds,
                    ));
                }

                return count($fileIds);
            });

            if ($count > 0) {
                JitterUtils::pause($this->batchJitterMs);
            }

            return $count;
        });
    }

    private function drainTaskGroupRecalculation(): int
    {
        return BatchUtils::drain(function (): int {
            $count = $this->transactionManager->run(function (): int {
                $taskGroupIds = $this->orphanCleanupRepository->deleteOrphanedTaskGroupTasksBatch($this->batchSize);
                $uniqueIds = array_values(array_unique($taskGroupIds));

                if ($uniqueIds !== []) {
                    $this->outbox->addMessage(
                        OutboxTypeEnum::TaskGroupRecalculationByGroupIdsRequested,
                        new TaskGroupRecalculationByGroupIdsRequestedEvent(taskGroupIds: $uniqueIds),
                    );
                }

                return count($taskGroupIds);
            });

            if ($count > 0) {
                JitterUtils::pause($this->batchJitterMs);
            }

            return $count;
        });
    }

    private function drainFileUploads(): int
    {
        return BatchUtils::drain(function (): int {
            $count = $this->transactionManager->run(function (): int {
                /** @var list<FileUploadCleanupItemModel> $items */
                $items = $this->orphanCleanupRepository->deleteOrphanedFileUploadsBatch($this->batchSize);
                $storageKeys = $this->purgeKeyService->storageKeysFor($items);

                if ($storageKeys !== []) {
                    $this->outbox->addMessages(array_map(
                        static fn (string $storageKey): OutboxMessageModel => new OutboxMessageModel(
                            OutboxTypeEnum::StoragePurge,
                            new StoragePurgeEvent(storageKey: $storageKey),
                        ),
                        $storageKeys,
                    ));
                }

                return count($items);
            });

            if ($count > 0) {
                JitterUtils::pause($this->batchJitterMs);
            }

            return $count;
        });
    }
}
