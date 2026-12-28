<?php

declare(strict_types=1);

namespace App\Application\UseCase\File\Action;

use App\Application\Port\TransactionManagerInterface;
use App\Application\Service\File\Lifecycle\StoragePurgeService;
use App\Application\Utils\Collection\BatchUtils;
use App\Shared\Utils\DateUtils;
use App\Shared\Utils\JitterUtils;
use DateTimeImmutable;

/**
 * Deletes stale upload sessions in short batches and queues storage purges for
 * their staging/final keys. On S3 an additional lifecycle rule on tmp/ acts as
 * a backstop for objects that never reached the database purge path.
 */
final readonly class FileCleanupUploadsUseCase
{
    public function __construct(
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

            $deleted = $this->transactionManager->run(
                fn (): int => $this->storagePurgeService->deleteExpiredUploads(
                    $now,
                    $staleBefore,
                    $completedBefore,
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
