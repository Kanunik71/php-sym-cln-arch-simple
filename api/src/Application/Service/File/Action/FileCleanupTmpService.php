<?php

declare(strict_types=1);

namespace App\Application\Service\File\Action;

use App\Application\Port\TransactionManagerInterface;
use App\Application\Service\File\Lifecycle\FileLifecycleService;
use App\Shared\Utils\JitterUtils;
use DateInterval;
use DateTimeImmutable;

final readonly class FileCleanupTmpService
{
    public function __construct(
        private FileLifecycleService $fileLifecycleService,
        private TransactionManagerInterface $transactionManager,
        private int $tmpTtlHours,
        private int $batchSize = 500,
        private int $batchJitterMs = 100,
    ) {
    }

    public function execute(): int
    {
        $updatedBefore = (new DateTimeImmutable())->sub(new DateInterval(sprintf('PT%dH', $this->tmpTtlHours)));
        $deletedCount = 0;

        while (true) {
            /** @var int $deletedInBatch */
            $deletedInBatch = $this->transactionManager->run(
                fn (): int => $this->fileLifecycleService->deleteExpiredTemporaryBatch(
                    $updatedBefore,
                    $this->batchSize,
                ),
            );
            $deletedCount += $deletedInBatch;

            if ($deletedInBatch < $this->batchSize) {
                return $deletedCount;
            }

            JitterUtils::pause($this->batchJitterMs);
        }
    }
}
