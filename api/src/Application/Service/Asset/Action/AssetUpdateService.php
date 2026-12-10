<?php

declare(strict_types=1);

namespace App\Application\Service\Asset\Action;

use App\Application\Exception\Asset\AssetNotFoundException;
use App\Application\Model\Asset\Action\AssetUpdateModel;
use App\Application\Model\Asset\AssetModel;
use App\Application\Model\Asset\Read\AssetViewModel;
use App\Application\Model\File\FileStorageChangesModel;
use App\Application\Policy\Asset\AssetAccessPolicy;
use App\Application\Port\Asset\AssetRepositoryInterface;
use App\Application\Port\TransactionManagerInterface;
use App\Application\Service\File\Lifecycle\FileLifecycleService;
use App\Application\ValueObject\Common\MoneyVo;
use LogicException;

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

        /**
         * @var array{0: AssetModel, 1: FileStorageChangesModel} $result
         */
        $result = $this->transactionManager->run(
            function () use ($updated, $model, $oldFileIds, $userId): array {
                $saved = $this->assetRepository->save(
                    $updated,
                    imageFileIds: $model->imageFileIds,
                );
                $changes = $this->fileLifecycleService->syncFileIds(
                    $oldFileIds,
                    $model->imageFileIds,
                    $userId,
                );

                return [$saved, $changes];
            },
        );
        [$savedAsset, $changes] = $result;

        $this->fileLifecycleService->applyChanges($changes);

        return $this->assetRepository->findView($savedAsset->id)
            ?? throw new LogicException(sprintf('Asset "%s" not found after save.', $savedAsset->id));
    }
}
