<?php

declare(strict_types=1);

namespace App\Application\UseCase\Asset\Action;

use App\Application\Exception\Asset\AssetNotFoundException;
use App\Application\Exception\Task\TaskNotFoundException;
use App\Application\Exception\Task\UnauthorizedTaskAccessException;
use App\Application\Model\Asset\Action\AssetCreateModel;
use App\Application\Model\Asset\AssetModel;
use App\Application\Model\Asset\Read\AssetViewModel;
use App\Application\Policy\Task\TaskAccessPolicy;
use App\Application\Port\Asset\AssetImageLinkInterface;
use App\Application\Port\Asset\AssetRepositoryInterface;
use App\Application\Port\Asset\AssetTaskLinkInterface;
use App\Application\Port\File\FileLockInterface;
use App\Application\Port\Task\TaskRepositoryInterface;
use App\Application\Port\TransactionManagerInterface;
use App\Application\Service\File\Lifecycle\FileAssignmentService;
use App\Application\Utils\Collection\CollectionUtils;
use App\Shared\Utils\UidUtils;
use DateTimeImmutable;

final readonly class AssetCreateUseCase
{
    public function __construct(
        private TaskAccessPolicy $taskAccessPolicy,
        private TaskRepositoryInterface $taskRepository,
        private AssetRepositoryInterface $assetRepository,
        private AssetImageLinkInterface $assetImageLink,
        private AssetTaskLinkInterface $assetTaskLink,
        private FileAssignmentService $fileAssignmentService,
        private FileLockInterface $fileLock,
        private TransactionManagerInterface $transactionManager,
    ) {
    }

    public function execute(
        AssetCreateModel $model,
        string $userId,
        string $accountId,
        ?string $taskId = null,
    ): AssetViewModel {
        $taskIds = $taskId === null ? $model->taskIds : [$taskId];

        // PREPARE: no locks, checks on immutable facts.
        $tasksById = CollectionUtils::keyById($this->taskRepository->listByIds($taskIds, $accountId));

        foreach ($taskIds as $id) {
            if (!isset($tasksById[$id])) {
                throw $id === $taskId ? TaskNotFoundException::forResource($id) : TaskNotFoundException::forPayload($id);
            }
        }

        $usersByTaskId = $this->taskRepository->listUsersByTaskIds($taskIds);
        if (!$this->taskAccessPolicy->canAccessAll($taskIds, $usersByTaskId, $userId)) {
            throw $taskId === null ? UnauthorizedTaskAccessException::forPayload() : UnauthorizedTaskAccessException::create();
        }

        $now = new DateTimeImmutable();
        $asset = new AssetModel(
            id: UidUtils::generateString(),
            accountId: $accountId,
            name: $model->name,
            price: $model->price,
            type: $model->type,
            ownerId: $userId,
            createdAt: $now,
            updatedAt: $now,
        );

        $fileChanges = $this->fileAssignmentService->diff([], $model->getFileIds());

        $savedAsset = $this->transactionManager->run(
            function () use ($asset, $taskIds, $model, $fileChanges, $userId, $accountId): AssetModel {
                // LOCK: files last; account scope and ownership are checked under the lock.
                $lockedFiles = $this->fileLock->lockForUpdateByIds($model->getFileIds());
                $this->fileAssignmentService->assertLockedAttachable(
                    $model->getFileIds(),
                    $lockedFiles,
                    $userId,
                    $accountId,
                );

                // MUTATE
                $saved = $this->assetRepository->save($asset);
                $this->assetImageLink->replace($saved->id, $model->imageFileIds);
                $this->assetTaskLink->replace($saved->id, $taskIds);
                $this->fileAssignmentService->apply($fileChanges);

                return $saved;
            },
        );

        return $this->assetRepository->findView($savedAsset->id, $accountId)
            ?? throw AssetNotFoundException::afterGet($savedAsset->id);
    }
}
