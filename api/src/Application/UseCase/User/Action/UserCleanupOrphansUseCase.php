<?php

declare(strict_types=1);

namespace App\Application\UseCase\User\Action;

use App\Application\Port\Auth\RefreshTokenRepositoryInterface;
use App\Application\Port\Transaction\TransactionManagerInterface;
use App\Application\Port\User\UserAvatarLinkInterface;
use App\Application\Utils\Collection\BatchUtils;
use App\Shared\Utils\JitterUtils;

/**
 * Repairs orphaned user rows in short batches: clears users.avatar_file_id
 * pointing at missing files and deletes refresh tokens of missing users.
 */
final readonly class UserCleanupOrphansUseCase
{
    public function __construct(
        private UserAvatarLinkInterface $userAvatarLink,
        private RefreshTokenRepositoryInterface $refreshTokenRepository,
        private TransactionManagerInterface $transactionManager,
        private int $batchSize = 500,
        private int $batchJitterMs = 100,
    ) {
    }

    public function execute(): int
    {
        $repaired = $this->drain(
            fn (): int => $this->userAvatarLink->clearOrphanedBatch($this->batchSize),
        );

        return $repaired + $this->drain(
            fn (): int => $this->refreshTokenRepository->deleteOrphanedBatch($this->batchSize),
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
