<?php

declare(strict_types=1);

namespace App\Application\UseCase\Asset\Action;

use App\Application\Exception\Asset\AssetNotFoundException;
use App\Application\Model\Asset\Action\AssetCreateModel;
use App\Application\Model\Asset\AssetModel;
use App\Application\Model\Asset\Read\AssetViewModel;
use App\Application\Policy\Task\TaskAccessPolicy;
use App\Application\Port\Asset\AssetImageLinkInterface;
use App\Application\Port\Asset\AssetRepositoryInterface;
use App\Application\Port\Asset\AssetTaskLinkInterface;
use App\Application\Port\File\FileLockInterface;
use App\Application\Port\Task\TaskLockInterface;
use App\Application\Port\TransactionManagerInterface;
use App\Application\Service\File\Lifecycle\FileAssignmentService;
use App\Application\ValueObject\Common\MoneyVo;
use App\Shared\Utils\UidUtils;
use DateTimeImmutable;

final readonly class AssetCreateUseCase
{
    public function __construct(
        private TaskAccessPolicy $taskAccessPolicy,
        private TaskLockInterface $taskLock,
        private AssetRepositoryInterface $assetRepository,
        private AssetImageLinkInterface $assetImageLink,
        private AssetTaskLinkInterface $assetTaskLink,
        private FileLockInterface $fileLock,
        private FileAssignmentService $fileAssignmentService,
        private TransactionManagerInterface $transactionManager,
    ) {
    }

    public function execute(AssetCreateModel $model, string $userId, ?string $taskId = null): AssetViewModel
    {
        $taskIds = $taskId === null ? $model->taskIds : [$taskId];

        // PREPARE: no DB state, no locks.
        $now = new DateTimeImmutable();
        $asset = new AssetModel(
            id: UidUtils::generateString(),
            name: $model->name,
            price: new MoneyVo($model->price),
            type: $model->type,
            ownerId: $userId,
            createdAt: $now,
            updatedAt: $now,
        );

        $fileChanges = $this->fileAssignmentService->prepare([], $model->getFileIds(), $userId);

        $savedAsset = $this->transactionManager->run(
            function () use ($asset, $taskIds, $taskId, $model, $userId, $fileChanges): AssetModel {
                // --- LOCK ---
                $tasksById = $this->taskLock->lockForKeyShareByIds($taskIds);
                $usersByTaskId = $this->taskLock->lockUsersForKeyShareByTaskIds($taskIds);
                $lockedFiles = $this->fileLock->lockForKeyShareByIds($fileChanges->newFileIds);

                // --- CHECK ---
                $this->taskAccessPolicy->assertTasksAccessible(
                    $taskIds,
                    $tasksById,
                    $usersByTaskId,
                    $taskId,
                    $userId,
                );
                $this->fileAssignmentService->assertLocked($fileChanges, $lockedFiles);

                // --- MUTATE ---
                $saved = $this->assetRepository->save($asset);
                $this->assetImageLink->replace($saved->id, $model->imageFileIds);
                $this->assetTaskLink->replace($saved->id, $taskIds);
                $this->fileAssignmentService->apply($fileChanges, $lockedFiles);

                return $saved;
            },
        );

        return $this->assetRepository->findView($savedAsset->id)
            ?? throw AssetNotFoundException::afterGet($savedAsset->id);
    }
}
