<?php

declare(strict_types=1);

namespace App\Application\Service\Asset\Lifecycle;

use App\Application\Exception\Asset\AssetNotFoundException;
use App\Application\Model\Asset\AssetModel;
use App\Application\Port\Asset\AssetRepositoryInterface;
use App\Application\Service\File\Lifecycle\FileLifecycleService;

final readonly class AssetLifecycleService
{
    public function __construct(
        private AssetRepositoryInterface $assetRepository,
        private FileLifecycleService $fileLifecycleService,
    ) {
    }

    public function delete(AssetModel $asset): void
    {
        $this->deleteRecords($asset);
    }

    /**
     * Deletes the asset (+ owned file DB rows) and records storage purges in the outbox.
     */
    public function deleteRecords(AssetModel $asset): void
    {
        $locked = $this->assetRepository->lockForUpdateByIds([$asset->id])[$asset->id]
            ?? throw AssetNotFoundException::forResource($asset->id);

        $fileIds = $this->assetRepository->listImageFileIds($locked->id);
        $this->assetRepository->delete($locked);
        $this->fileLifecycleService->deleteRecords($fileIds, excludeAssetId: $locked->id);
    }
}
