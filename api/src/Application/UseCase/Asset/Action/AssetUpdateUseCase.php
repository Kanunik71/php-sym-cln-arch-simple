<?php

declare(strict_types=1);

namespace App\Application\UseCase\Asset\Action;

use App\Application\Exception\Asset\AssetNotFoundException;
use App\Application\Model\Asset\Action\AssetUpdateModel;
use App\Application\Model\Asset\AssetModel;
use App\Application\Model\Asset\Read\AssetViewModel;
use App\Application\Policy\Asset\AssetAccessPolicy;
use App\Application\Port\Asset\AssetImageLinkInterface;
use App\Application\Port\Asset\AssetRepositoryInterface;
use App\Application\Port\File\FileLockInterface;
use App\Application\Port\TransactionManagerInterface;
use App\Application\Service\File\Lifecycle\FileAssignmentService;

final readonly class AssetUpdateUseCase
{
    public function __construct(
        private AssetAccessPolicy $assetAccessPolicy,
        private AssetRepositoryInterface $assetRepository,
        private AssetImageLinkInterface $assetImageLink,
        private FileLockInterface $fileLock,
        private FileAssignmentService $fileAssignmentService,
        private TransactionManagerInterface $transactionManager,
    ) {
    }

    public function execute(AssetUpdateModel $model, string $userId, string $assetId): AssetViewModel
    {
        // PREPARE: no locks, checks on immutable facts.
        $asset = $this->assetRepository->findById($assetId)
            ?? throw AssetNotFoundException::forResource($assetId);

        $this->assetAccessPolicy->assertUserCanAccess($asset, $userId);

        $updated = $asset->withNameAndPrice($model->name, $model->price);

        $fileChanges = $this->fileAssignmentService->prepare(
            $this->assetRepository->listFileIds($assetId),
            $model->getFileIds(),
            $userId,
        );

        // TRANSACTION
        $savedAsset = $this->transactionManager->run(
            function () use ($updated, $fileChanges): AssetModel {
                // --- LOCK ---
                $lockedFiles = $this->fileLock->lockForKeyShareByIds($fileChanges->newFileIds);

                // --- CHECK ---
                $this->fileAssignmentService->assertLocked($fileChanges, $lockedFiles);

                // --- MUTATE ---
                $saved = $this->assetRepository->update($updated);
                $this->assetImageLink->replace($saved->id, $fileChanges->newFileIds);
                $this->fileAssignmentService->apply($fileChanges, $lockedFiles);

                return $saved;
            },
        );

        return $this->assetRepository->findView($savedAsset->id)
            ?? throw AssetNotFoundException::afterGet($savedAsset->id);
    }
}
