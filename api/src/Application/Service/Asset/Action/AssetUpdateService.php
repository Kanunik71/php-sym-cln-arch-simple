<?php

declare(strict_types=1);

namespace App\Application\Service\Asset\Action;

use App\Application\Exception\Asset\AssetNotFoundException;
use App\Application\Model\Asset\Action\AssetUpdateModel;
use App\Application\Model\Asset\AssetModel;
use App\Application\Model\Asset\Read\AssetViewModel;
use App\Application\Policy\Asset\AssetAccessPolicy;
use App\Application\Port\Asset\AssetImageLinkInterface;
use App\Application\Port\Asset\AssetRepositoryInterface;
use App\Application\Port\TransactionManagerInterface;
use App\Application\Service\File\Lifecycle\FileAssignmentService;
use App\Application\ValueObject\Common\MoneyVo;

final readonly class AssetUpdateService
{
    public function __construct(
        private AssetAccessPolicy $assetAccessPolicy,
        private AssetRepositoryInterface $assetRepository,
        private AssetImageLinkInterface $assetImageLink,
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

        $fileChanges = $this->fileAssignmentService->prepare(
            $this->assetRepository->listFileIds($assetId),
            $model->getFileIds(),
            $userId,
        );

        // TRANSACTION: writes only.
        $savedAsset = $this->transactionManager->run(
            function () use ($asset, $model, $fileChanges): AssetModel {
                $updated = $asset->withNameAndPrice($model->name, new MoneyVo($model->price));
                $saved = $this->assetRepository->update($updated);
                $this->assetImageLink->replace($saved->id, $fileChanges->newFileIds);
                $this->fileAssignmentService->apply($fileChanges);

                return $saved;
            },
        );

        return $this->assetRepository->findView($savedAsset->id)
            ?? throw AssetNotFoundException::afterGet($savedAsset->id);
    }
}
