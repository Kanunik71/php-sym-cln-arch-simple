<?php

declare(strict_types=1);

namespace App\Application\UseCase\Asset\Action;

use App\Application\Port\Asset\AssetImageLinkInterface;
use App\Application\Port\Asset\AssetTaskLinkInterface;
use App\Application\Port\TransactionManagerInterface;
use App\Application\Service\File\Lifecycle\FileAssignmentService;
use App\Application\Utils\Collection\BatchUtils;
use App\Shared\Utils\JitterUtils;

/**
 * Repairs orphaned asset links in short batches: removes image links whose
 * asset or file row is missing (queuing file.detached) and task links whose
 * asset or task row is missing.
 */
final readonly class AssetCleanupOrphansUseCase
{
    public function __construct(
        private AssetImageLinkInterface $assetImageLink,
        private AssetTaskLinkInterface $assetTaskLink,
        private FileAssignmentService $fileAssignmentService,
        private TransactionManagerInterface $transactionManager,
        private int $batchSize = 500,
        private int $batchJitterMs = 100,
    ) {
    }

    public function execute(): int
    {
        $repaired = $this->drain(function (): int {
            $fileIds = $this->assetImageLink->deleteOrphanedBatch($this->batchSize);
            $this->fileAssignmentService->detach(array_values(array_unique($fileIds)));

            return count($fileIds);
        });

        return $repaired + $this->drain(
            fn (): int => $this->assetTaskLink->deleteOrphanedBatch($this->batchSize),
        );
    }

    /**
     * @param callable(): int $batch
     */
    private function drain(callable $batch): int
    {
        return BatchUtils::drain(function () use ($batch): int {
            $count = $this->transactionManager->run($batch);

            if ($count > 0) {
                JitterUtils::pause($this->batchJitterMs);
            }

            return $count;
        });
    }
}
