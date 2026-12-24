<?php

declare(strict_types=1);

namespace App\Application\UseCase\File\Action;

use App\Application\Port\TransactionManagerInterface;
use App\Application\Service\File\Lifecycle\FileLifecycleService;
use App\Application\Utils\Collection\BatchUtils;
use App\Shared\Utils\DateUtils;
use App\Shared\Utils\JitterUtils;
use DateTimeImmutable;

final readonly class FileCleanupTmpUseCase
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
        $updatedBefore = DateUtils::subHours(new DateTimeImmutable(), $this->tmpTtlHours);

        return BatchUtils::drain(function () use ($updatedBefore): int {
            $deleted = $this->transactionManager->run(
                fn (): int => $this->fileLifecycleService->deleteExpiredTemporaryBatch(
                    $updatedBefore,
                    $this->batchSize,
                ),
            );

            if ($deleted > 0) {
                JitterUtils::pause($this->batchJitterMs);
            }

            return $deleted;
        });
    }
}
