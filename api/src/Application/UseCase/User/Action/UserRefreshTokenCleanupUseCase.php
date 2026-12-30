<?php

declare(strict_types=1);

namespace App\Application\UseCase\User\Action;

use App\Application\Port\Auth\RefreshTokenRepositoryInterface;
use App\Application\Port\Transaction\TransactionManagerInterface;
use App\Shared\Utils\DateUtils;
use App\Shared\Utils\JitterUtils;
use DateTimeImmutable;

final readonly class UserRefreshTokenCleanupUseCase
{
    public function __construct(
        private RefreshTokenRepositoryInterface $refreshTokenRepository,
        private TransactionManagerInterface $transactionManager,
        private int $cleanupRetentionSeconds,
        private int $batchSize = 1000,
        private int $batchJitterMs = 100,
    ) {
    }

    public function execute(): int
    {
        $threshold = DateUtils::subSeconds(new DateTimeImmutable(), $this->cleanupRetentionSeconds);
        $deletedCount = 0;

        while (true) {
            /** @var int $deletedInBatch */
            $deletedInBatch = $this->transactionManager->run(
                fn (): int => $this->refreshTokenRepository->deleteExpiredBatchBefore(
                    $threshold,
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
