<?php

declare(strict_types=1);

namespace App\Application\UseCase\Asset\Action;

use App\Application\Exception\Asset\AssetNotFoundException;
use App\Application\Exception\Asset\UnauthorizedAssetAccessException;
use App\Application\Model\Asset\Action\AssetUpdateModel;
use App\Application\Model\Asset\AssetModel;
use App\Application\Model\Asset\Read\AssetViewModel;
use App\Application\Policy\Asset\AssetAccessPolicy;
use App\Application\Port\Asset\AssetImageLinkInterface;
use App\Application\Port\Asset\AssetRepositoryInterface;
use App\Application\Port\File\FileRepositoryInterface;
use App\Application\Port\TransactionManagerInterface;
use App\Application\Service\File\Lifecycle\FileAssignmentService;
use App\Application\Utils\Collection\CollectionUtils;

final readonly class AssetUpdateUseCase
{
    public function __construct(
        private AssetAccessPolicy $assetAccessPolicy,
        private AssetRepositoryInterface $assetRepository,
        private AssetImageLinkInterface $assetImageLink,
        private FileAssignmentService $fileAssignmentService,
        private FileRepositoryInterface $fileRepository,
        private TransactionManagerInterface $transactionManager,
    ) {
    }

    public function execute(
        AssetUpdateModel $model,
        string $userId,
        string $assetId,
        string $accountId,
    ): AssetViewModel {
        // PREPARE: no locks, checks on immutable facts.
        $asset = $this->assetRepository->findById($assetId, $accountId)
            ?? throw AssetNotFoundException::forResource($assetId);

        if (!$this->assetAccessPolicy->canAccess($asset->ownerId, $userId)) {
            throw UnauthorizedAssetAccessException::create();
        }

        $updated = $asset->withNameAndPrice($model->name, $model->price);

        $fileChanges = $this->fileAssignmentService->diff(
            $this->assetImageLink->listImageFileIds($assetId),
            $model->getFileIds(),
        );
        $filesById = CollectionUtils::keyById($this->fileRepository->listByIds($model->getFileIds()));
        $this->fileAssignmentService->assertAttachable(
            $model->getFileIds(),
            $filesById,
            $userId,
        );

        // TRANSACTION
        $savedAsset = $this->transactionManager->run(
            function () use ($updated, $fileChanges): AssetModel {
                // MUTATE
                $saved = $this->assetRepository->update($updated);
                $this->assetImageLink->replace($saved->id, $fileChanges->newFileIds);
                $this->fileAssignmentService->apply($fileChanges);

                return $saved;
            },
        );

        return $this->assetRepository->findView($savedAsset->id, $accountId)
            ?? throw AssetNotFoundException::afterGet($savedAsset->id);
    }
}
