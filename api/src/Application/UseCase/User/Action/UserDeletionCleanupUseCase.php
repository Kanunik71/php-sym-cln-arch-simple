<?php

declare(strict_types=1);

namespace App\Application\UseCase\User\Action;

use App\Application\Model\User\Read\UserDeletionCleanupResultModel;
use App\Application\Port\Auth\RefreshTokenRepositoryInterface;
use App\Application\Port\TransactionManagerInterface;
use App\Application\Port\User\UserRepositoryInterface;
use App\Application\UseCase\Asset\Action\AssetDeleteOwnedByUserUseCase;
use App\Application\UseCase\File\Action\FileDeleteOwnedByUserUseCase;
use App\Application\UseCase\File\Action\FileUploadDeleteOwnedByUserUseCase;
use App\Application\UseCase\Notification\Action\NotificationPreferenceDeleteOwnedByUserUseCase;
use App\Application\UseCase\Task\Action\TaskDeleteOwnedByUserUseCase;
use App\Application\UseCase\Task\Action\TaskUnassignUserUseCase;
use App\Application\UseCase\TaskGroup\Action\TaskGroupDeleteOwnedByUserUseCase;
use App\Application\Utils\Collection\BatchUtils;
use App\Shared\Utils\JitterUtils;

/**
 * Background cleanup of soft-deleted users: drives each domain's use case in
 * keyset batches, then hard-deletes the user row.
 */
final readonly class UserDeletionCleanupUseCase
{
    public function __construct(
        private UserRepositoryInterface $userRepository,
        private RefreshTokenRepositoryInterface $refreshTokenRepository,
        private TaskDeleteOwnedByUserUseCase $taskDeleteOwnedByUserUseCase,
        private TaskUnassignUserUseCase $taskUnassignUserUseCase,
        private AssetDeleteOwnedByUserUseCase $assetDeleteOwnedByUserUseCase,
        private FileDeleteOwnedByUserUseCase $fileDeleteOwnedByUserUseCase,
        private FileUploadDeleteOwnedByUserUseCase $fileUploadDeleteOwnedByUserUseCase,
        private TaskGroupDeleteOwnedByUserUseCase $taskGroupDeleteOwnedByUserUseCase,
        private NotificationPreferenceDeleteOwnedByUserUseCase $preferenceDeleteOwnedByUserUseCase,
        private TransactionManagerInterface $transactionManager,
        private int $batchSize = 500,
        private int $batchJitterMs = 100,
    ) {
    }

    public function execute(): UserDeletionCleanupResultModel
    {
        $purged = 0;

        BatchUtils::stream(
            fetch: fn (string $cursor): array => $this->userRepository->listDeletedIdsBatch($cursor, $this->batchSize),
            cursorOf: static fn (array $batch): string => BatchUtils::last($batch),
            handle: function (array $batch) use (&$purged): void {
                foreach ($batch as $userId) {
                    $this->taskDeleteOwnedByUserUseCase->execute($userId);
                    $this->taskUnassignUserUseCase->execute($userId);
                    $this->assetDeleteOwnedByUserUseCase->execute($userId);
                    $this->fileDeleteOwnedByUserUseCase->execute($userId);
                    $this->fileUploadDeleteOwnedByUserUseCase->execute($userId);
                    $this->taskGroupDeleteOwnedByUserUseCase->execute($userId);
                    $this->preferenceDeleteOwnedByUserUseCase->execute($userId);
                    $this->purgeUserRow($userId);
                    ++$purged;
                }

                JitterUtils::pause($this->batchJitterMs);
            },
        );

        return new UserDeletionCleanupResultModel($purged);
    }

    private function purgeUserRow(string $userId): void
    {
        $this->transactionManager->run(function () use ($userId): void {
            $this->refreshTokenRepository->deleteAllForUser($userId);
            $this->userRepository->deletePermanently($userId);
        });
    }
}
