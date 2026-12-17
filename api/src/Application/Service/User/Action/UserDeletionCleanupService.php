<?php

declare(strict_types=1);

namespace App\Application\Service\User\Action;

use App\Application\Model\User\Read\UserDeletionCleanupResultModel;
use App\Application\Port\Auth\RefreshTokenRepositoryInterface;
use App\Application\Port\TransactionManagerInterface;
use App\Application\Port\User\UserRepositoryInterface;
use App\Application\Service\Asset\Action\AssetDeleteOwnedByUserService;
use App\Application\Service\File\Action\FileDeleteOwnedByUserService;
use App\Application\Service\Notification\Action\NotificationPreferenceDeleteOwnedByUserService;
use App\Application\Service\Task\Action\TaskDeleteOwnedByUserService;
use App\Application\Service\Task\Action\TaskUnassignUserService;
use App\Application\Service\TaskGroup\Action\TaskGroupDeleteOwnedByUserService;
use App\Application\Utils\Collection\BatchUtils;
use App\Shared\Utils\JitterUtils;

/**
 * Background cleanup of soft-deleted users: drives each domain's use case in
 * keyset batches, then hard-deletes the user row.
 */
final readonly class UserDeletionCleanupService
{
    public function __construct(
        private UserRepositoryInterface $userRepository,
        private RefreshTokenRepositoryInterface $refreshTokenRepository,
        private TaskDeleteOwnedByUserService $taskDeleteOwnedByUserService,
        private TaskUnassignUserService $taskUnassignUserService,
        private AssetDeleteOwnedByUserService $assetDeleteOwnedByUserService,
        private FileDeleteOwnedByUserService $fileDeleteOwnedByUserService,
        private TaskGroupDeleteOwnedByUserService $taskGroupDeleteOwnedByUserService,
        private NotificationPreferenceDeleteOwnedByUserService $preferenceDeleteOwnedByUserService,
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
                    $this->taskDeleteOwnedByUserService->execute($userId);
                    $this->taskUnassignUserService->execute($userId);
                    $this->assetDeleteOwnedByUserService->execute($userId);
                    $this->preferenceDeleteOwnedByUserService->execute($userId);
                    $this->fileDeleteOwnedByUserService->execute($userId);
                    $this->taskGroupDeleteOwnedByUserService->execute($userId);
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
