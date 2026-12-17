<?php

declare(strict_types=1);

namespace App\Application\Service\Asset\Action;

use App\Application\Exception\Asset\AssetNotFoundException;
use App\Application\Model\Asset\Action\AssetCreateModel;
use App\Application\Model\Asset\AssetModel;
use App\Application\Model\Asset\Read\AssetViewModel;
use App\Application\Policy\File\AttachFilePolicy;
use App\Application\Policy\Task\TaskAccessPolicy;
use App\Application\Port\Asset\AssetImageLinkInterface;
use App\Application\Port\Asset\AssetRepositoryInterface;
use App\Application\Port\Asset\AssetTaskLinkInterface;
use App\Application\Port\File\FileRepositoryInterface;
use App\Application\Port\Task\TaskRepositoryInterface;
use App\Application\Port\TransactionManagerInterface;
use App\Application\Service\File\Lifecycle\FileLifecycleService;
use App\Application\ValueObject\Common\MoneyVo;
use App\Shared\Utils\UidUtils;
use DateTimeImmutable;

final readonly class AssetCreateService
{
    public function __construct(
        private TaskAccessPolicy $taskAccessPolicy,
        private AttachFilePolicy $attachFilePolicy,
        private TaskRepositoryInterface $taskRepository,
        private FileRepositoryInterface $fileRepository,
        private AssetRepositoryInterface $assetRepository,
        private AssetImageLinkInterface $assetImageLink,
        private AssetTaskLinkInterface $assetTaskLink,
        private FileLifecycleService $fileLifecycleService,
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

        $savedAsset = $this->transactionManager->run(
            function () use ($asset, $taskIds, $taskId, $model, $userId): AssetModel {
                // --- LOCK ---
                $tasksById = $this->taskRepository->lockForKeyShareByIds($taskIds);
                $usersByTaskId = $this->taskRepository->lockUsersForKeyShareByTaskIds($taskIds);

                // --- CHECK ---
                $this->taskAccessPolicy->assertTasksAccessible(
                    $taskIds,
                    $tasksById,
                    $usersByTaskId,
                    $taskId,
                    $userId,
                );

                $filesById = $this->fileRepository->lockForKeyShareByIds($model->imageFileIds);

                $this->attachFilePolicy->assertCanAttachFiles(
                    $model->imageFileIds,
                    $filesById,
                    $userId,
                );

                // --- MUTATE ---
                $saved = $this->assetRepository->save($asset);
                $this->assetImageLink->replace($saved->id, $model->imageFileIds);
                $this->assetTaskLink->replace($saved->id, $taskIds);
                $this->fileLifecycleService->promote($filesById);

                return $saved;
            },
        );

        return $this->assetRepository->findView($savedAsset->id)
            ?? throw AssetNotFoundException::afterGet($savedAsset->id);
    }
}
