<?php

declare(strict_types=1);

namespace App\Application\Service\Asset\Action;

use App\Application\Exception\Asset\AssetNotFoundException;
use App\Application\Model\Asset\Action\AssetUpdateModel;
use App\Application\Model\Asset\AssetModel;
use App\Application\Model\Asset\Read\AssetViewModel;
use App\Application\Policy\Asset\AssetAccessPolicy;
use App\Application\Port\Asset\AssetRepositoryInterface;
use App\Application\Port\TransactionManagerInterface;
use App\Application\Service\File\Lifecycle\FileLifecycleService;
use App\Application\ValueObject\Common\MoneyVo;

final readonly class AssetUpdateService
{
    public function __construct(
        private AssetAccessPolicy $assetAccessPolicy,
        private AssetRepositoryInterface $assetRepository,
        private FileLifecycleService $fileLifecycleService,
        private TransactionManagerInterface $transactionManager,
    ) {
    }

    public function execute(AssetUpdateModel $model, string $userId, string $assetId): AssetViewModel
    {
        $asset = $this->assetRepository->findById($assetId) ?? throw AssetNotFoundException::forResource($assetId);

        $this->assetAccessPolicy->assertUserCanAccess($asset, $userId);

        $oldFileIds = $this->assetRepository->listImageFileIds($asset->id);

        $updated = $asset->withNameAndPrice($model->name, new MoneyVo($model->price));

        $this->fileLifecycleService->assertFilesExist($model->imageFileIds);

        $savedAsset = $this->transactionManager->run(
            function () use ($updated, $model, $oldFileIds, $userId): AssetModel {
                $saved = $this->assetRepository->save(
                    $updated,
                    imageFileIds: $model->imageFileIds,
                );
                $this->fileLifecycleService->syncFileIds(
                    $oldFileIds,
                    $model->imageFileIds,
                    $userId,
                );

                return $saved;
            },
        );

        return $this->assetRepository->findView($savedAsset->id)
            ?? throw AssetNotFoundException::afterGet($savedAsset->id);
    }
}
