<?php

declare(strict_types=1);

namespace App\Application\Service\Asset\Lifecycle;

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

    /**
     * Deletes the already locked asset (+ owned file links) and releases its
     * image files for orphan cleanup in the outbox.
     */
    public function delete(AssetModel $asset): void
    {
        $fileIds = $this->assetRepository->listFileIds($asset->id);
        $this->assetRepository->delete($asset);

        $this->fileAssignmentService->apply($this->fileAssignmentService->diff($fileIds, []), []);
    }
}
