<?php

declare(strict_types=1);

namespace App\Application\UseCase\Integrity\Action;

use App\Application\Model\Integrity\Read\OrphanCleanupResultModel;
use App\Application\Port\Integrity\OrphanCleanupRepositoryInterface;
use App\Application\UseCase\Asset\Action\AssetCleanupOrphansUseCase;
use App\Application\UseCase\Asset\Action\AssetDeleteOwnedByUserUseCase;
use App\Application\UseCase\File\Action\FileDeleteOwnedByUserUseCase;
use App\Application\UseCase\File\Action\FileUploadDeleteOwnedByUserUseCase;
use App\Application\UseCase\Notification\Action\NotificationPreferenceDeleteOwnedByUserUseCase;
use App\Application\UseCase\Task\Action\TaskCleanupOrphansUseCase;
use App\Application\UseCase\Task\Action\TaskDeleteOwnedByUserUseCase;
use App\Application\UseCase\Task\Action\TaskUnassignUserUseCase;
use App\Application\UseCase\TaskGroup\Action\TaskGroupCleanupOrphansUseCase;
use App\Application\UseCase\TaskGroup\Action\TaskGroupDeleteOwnedByUserUseCase;
use App\Application\UseCase\User\Action\UserCleanupOrphansUseCase;
use App\Application\Utils\Collection\BatchUtils;
use App\Shared\Utils\JitterUtils;

/**
 * Background reconciliation of rows referencing missing parent rows. Finds
 * missing owners and delegates every repair to the owning domain use cases.
 */
final readonly class OrphanCleanupUseCase
{
    public function __construct(
        private OrphanCleanupRepositoryInterface $orphanCleanupRepository,
        private TaskDeleteOwnedByUserUseCase $taskDeleteOwnedByUserUseCase,
        private TaskUnassignUserUseCase $taskUnassignUserUseCase,
        private AssetDeleteOwnedByUserUseCase $assetDeleteOwnedByUserUseCase,
        private FileDeleteOwnedByUserUseCase $fileDeleteOwnedByUserUseCase,
        private FileUploadDeleteOwnedByUserUseCase $fileUploadDeleteOwnedByUserUseCase,
        private TaskGroupDeleteOwnedByUserUseCase $taskGroupDeleteOwnedByUserUseCase,
        private NotificationPreferenceDeleteOwnedByUserUseCase $preferenceDeleteOwnedByUserUseCase,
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
        $repaired = $this->cleanupMissingOwners();
        $repaired += $this->assetCleanupOrphansUseCase->execute();
        $repaired += $this->taskCleanupOrphansUseCase->execute();
        $repaired += $this->taskGroupCleanupOrphansUseCase->execute();
        $repaired += $this->userCleanupOrphansUseCase->execute();

        return new OrphanCleanupResultModel($repaired);
    }

    private function cleanupMissingOwners(): int
    {
        $repaired = 0;

        BatchUtils::stream(
            fetch: fn (string $cursor): array => $this->orphanCleanupRepository->listMissingOwnerIdsBatch(
                $cursor,
                $this->batchSize,
            ),
            cursorOf: static fn (array $batch): string => BatchUtils::last($batch),
            handle: function (array $batch) use (&$repaired): void {
                foreach ($batch as $ownerId) {
                    $this->taskDeleteOwnedByUserUseCase->execute($ownerId);
                    $this->taskUnassignUserUseCase->execute($ownerId);
                    $this->assetDeleteOwnedByUserUseCase->execute($ownerId);
                    $this->fileDeleteOwnedByUserUseCase->execute($ownerId);
                    $this->fileUploadDeleteOwnedByUserUseCase->execute($ownerId);
                    $this->taskGroupDeleteOwnedByUserUseCase->execute($ownerId);
                    $this->preferenceDeleteOwnedByUserUseCase->execute($ownerId);
                    ++$repaired;
                }

                JitterUtils::pause($this->batchJitterMs);
            },
        );

        return $repaired;
    }
}
