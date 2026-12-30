<?php

declare(strict_types=1);

namespace App\Application\UseCase\Integrity\Action;

use App\Application\Model\Integrity\Read\OrphanCleanupResultModel;
use App\Application\Port\Account\AccountRepositoryInterface;
use App\Application\Port\Integrity\OrphanCleanupRepositoryInterface;
use App\Application\Port\Notification\NotificationPreferenceRepositoryInterface;
use App\Application\Port\Task\TaskRepositoryInterface;
use App\Application\Port\Transaction\TransactionManagerInterface;
use App\Application\Service\File\Lifecycle\StoragePurgeService;
use App\Application\UseCase\Asset\Action\AssetCleanupOrphansUseCase;
use App\Application\UseCase\Task\Action\TaskCleanupOrphansUseCase;
use App\Application\UseCase\TaskGroup\Action\TaskGroupCleanupOrphansUseCase;
use App\Application\UseCase\User\Action\UserCleanupOrphansUseCase;
use App\Application\Utils\Collection\BatchUtils;
use App\Shared\Utils\JitterUtils;

/**
 * Background reconciliation of rows referencing missing parent rows. Finds
 * missing users/accounts and delegates every repair to the owning ports and
 * domain cleanup use cases.
 */
final readonly class OrphanCleanupUseCase
{
    public function __construct(
        private OrphanCleanupRepositoryInterface $orphanCleanupRepository,
        private TaskRepositoryInterface $taskRepository,
        private NotificationPreferenceRepositoryInterface $preferenceRepository,
        private AccountRepositoryInterface $accountRepository,
        private StoragePurgeService $storagePurgeService,
        private TransactionManagerInterface $transactionManager,
        private AssetCleanupOrphansUseCase $assetCleanupOrphansUseCase,
        private TaskCleanupOrphansUseCase $taskCleanupOrphansUseCase,
        private TaskGroupCleanupOrphansUseCase $taskGroupCleanupOrphansUseCase,
        private UserCleanupOrphansUseCase $userCleanupOrphansUseCase,
        private int $batchSize = 500,
        private int $batchJitterMs = 100,
    ) {
    }

    public function execute(): OrphanCleanupResultModel
    {
        $repaired = $this->cleanupMissingUsers();
        $repaired += $this->cleanupMissingAccounts();
        $repaired += $this->assetCleanupOrphansUseCase->execute();
        $repaired += $this->taskCleanupOrphansUseCase->execute();
        $repaired += $this->taskGroupCleanupOrphansUseCase->execute();
        $repaired += $this->userCleanupOrphansUseCase->execute();

        return new OrphanCleanupResultModel($repaired);
    }

    private function cleanupMissingUsers(): int
    {
        $repaired = 0;

        BatchUtils::stream(
            fetch: fn (string $cursor): array => $this->orphanCleanupRepository->listMissingUserIdsBatch(
                $cursor,
                $this->batchSize,
            ),
            cursorOf: static fn (array $batch): string => BatchUtils::last($batch),
            handle: function (array $batch) use (&$repaired): void {
                foreach ($batch as $userId) {
                    $this->transactionManager->run(
                        function () use ($userId): void {
                            $this->taskRepository->deleteUsersByUserId($userId);
                            $this->storagePurgeService->deleteUploadsByOwnerId($userId);
                            $this->preferenceRepository->deleteAllForUser($userId);
                            $this->accountRepository->deleteMembershipsByUserId($userId);
                        },
                    );
                    ++$repaired;
                }

                JitterUtils::pause($this->batchJitterMs);
            },
        );

        return $repaired;
    }

    private function cleanupMissingAccounts(): int
    {
        $repaired = 0;

        BatchUtils::stream(
            fetch: fn (string $cursor): array => $this->orphanCleanupRepository->listMissingAccountIdsBatch(
                $cursor,
                $this->batchSize,
            ),
            cursorOf: static fn (array $batch): string => BatchUtils::last($batch),
            handle: function (array $batch) use (&$repaired): void {
                foreach ($batch as $accountId) {
                    $this->transactionManager->run(
                        function () use ($accountId): void {
                            $this->storagePurgeService->deleteUploadsByAccountId($accountId);
                            $this->preferenceRepository->deleteAllForAccount($accountId);
                            $this->accountRepository->deleteAllMembersByAccountId($accountId);
                        },
                    );
                    ++$repaired;
                }

                JitterUtils::pause($this->batchJitterMs);
            },
        );

        return $repaired;
    }
}
