<?php

declare(strict_types=1);

namespace App\Application\UseCase\File\Action;

use App\Application\Enum\File\FileUploadStatusEnum;
use App\Application\Model\File\FileModel;
use App\Application\Port\File\FileRepositoryInterface;
use App\Application\Port\File\FileUploadRepositoryInterface;
use App\Application\Port\Transaction\TransactionManagerInterface;
use App\Application\Service\File\Lifecycle\FileLifecycleService;
use App\Application\Service\File\Lifecycle\StoragePurgeService;
use App\Application\Utils\Collection\BatchUtils;
use App\Shared\Utils\DateUtils;
use App\Shared\Utils\JitterUtils;
use DateTimeImmutable;

/**
 * Deletes stale upload sessions in short batches. Pending/confirming/failed
 * sessions queue storage purges for their staging/final keys; expired completed
 * sessions keep the file when it is referenced or hard-delete an unreferenced
 * upload candidate together with its storage purge.
 */
final readonly class FileCleanupUploadsUseCase
{
    public function __construct(
        private FileUploadRepositoryInterface $uploadRepository,
        private FileRepositoryInterface $fileRepository,
        private FileLifecycleService $fileLifecycleService,
        private StoragePurgeService $storagePurgeService,
        private TransactionManagerInterface $transactionManager,
        private int $completedRetentionHours = 24,
        private int $confirmingStaleSeconds = 300,
        private int $batchSize = 500,
        private int $batchJitterMs = 100,
    ) {
    }

    public function execute(): int
    {
        return BatchUtils::drain(function (): int {
            $now = new DateTimeImmutable();
            $staleBefore = DateUtils::subSeconds($now, $this->confirmingStaleSeconds);
            $completedBefore = DateUtils::subHours($now, $this->completedRetentionHours);

            $deleted = $this->transactionManager->run(function () use ($now, $staleBefore, $completedBefore): int {
                $items = $this->uploadRepository->deleteExpiredBatch(
                    $now,
                    $staleBefore,
                    $completedBefore,
                    $this->batchSize,
                );

                $storageKeys = [];
                $completedFileIds = [];

                foreach ($items as $item) {
                    if ($item->status === FileUploadStatusEnum::Completed) {
                        $completedFileIds[] = $item->id;

                        continue;
                    }

                    $storageKeys[] = $item->stagingKey;
                    $storageKeys[] = FileModel::storageKey($item->id);
                }

                $this->storagePurgeService->queueStoragePurge($storageKeys);

                if ($completedFileIds !== []) {
                    $files = $this->fileRepository->listByIds($completedFileIds);
                    $this->fileLifecycleService->deleteUnreferencedCandidates($files);
                }

                return count($items);
            });

            if ($deleted > 0) {
                JitterUtils::pause($this->batchJitterMs);
            }

            return $deleted;
        });
    }
}
