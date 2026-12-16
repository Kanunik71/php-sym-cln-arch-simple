<?php

declare(strict_types=1);

namespace App\Application\Service\File\Lifecycle;

use App\Application\Port\TransactionManagerInterface;
use DateInterval;
use DateTimeImmutable;

final readonly class FileCleanupTmpService
{
    public function __construct(
        private FileLifecycleService $fileLifecycleService,
        private TransactionManagerInterface $transactionManager,
        private int $tmpTtlHours,
        private int $batchSize = 500,
    ) {
    }

    public function execute(): int
    {
        $updatedBefore = (new DateTimeImmutable())->sub(new DateInterval(sprintf('PT%dH', $this->tmpTtlHours)));
        $deletedCount = 0;

        do {
            /** @var int $deletedInBatch */
            $deletedInBatch = $this->transactionManager->run(
                fn (): int => $this->fileLifecycleService->deleteExpiredTemporaryBatch(
                    $updatedBefore,
                    $this->batchSize,
                ),
            );
            $deletedCount += $deletedInBatch;
        } while ($deletedInBatch === $this->batchSize);

        return $deletedCount;
    }
}
