<?php

declare(strict_types=1);

namespace App\Application\Service\Asset\Lifecycle;

use App\Application\Exception\Asset\AssetNotFoundException;
use App\Application\Model\Asset\AssetModel;
use App\Application\Port\Asset\AssetRepositoryInterface;
use App\Application\Service\File\Lifecycle\FileAssignmentService;

final readonly class AssetLifecycleService
{
    public function __construct(
        private AssetRepositoryInterface $assetRepository,
        private FileAssignmentService $fileAssignmentService,
    ) {
    }

    public function delete(AssetModel $asset): void
    {
        $this->deleteRecords($asset);
    }

    /**
     * Deletes the asset (+ owned file links) and releases its image files for
     * orphan cleanup in the outbox.
     */
    public function deleteRecords(AssetModel $asset): void
    {
        $locked = $this->assetRepository->lockForUpdateByIds([$asset->id])[$asset->id]
            ?? throw AssetNotFoundException::forResource($asset->id);

        $fileIds = $this->assetRepository->listFileIds($locked->id);
        $this->assetRepository->delete($locked);

        $this->fileAssignmentService->apply($this->fileAssignmentService->diff($fileIds, []));
    }
}
