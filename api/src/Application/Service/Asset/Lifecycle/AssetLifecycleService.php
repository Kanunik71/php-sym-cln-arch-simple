<?php

declare(strict_types=1);

namespace App\Application\Service\Asset\Lifecycle;

use App\Application\Port\Asset\AssetImageLinkInterface;
use App\Application\Port\Asset\AssetRepositoryInterface;
use App\Application\Port\Asset\AssetTaskLinkInterface;
use App\Application\Service\File\Lifecycle\FileAssignmentService;

final readonly class AssetLifecycleService
{
    public function __construct(
        private AssetRepositoryInterface $assetRepository,
        private AssetImageLinkInterface $assetImageLink,
        private AssetTaskLinkInterface $assetTaskLink,
        private FileAssignmentService $fileAssignmentService,
    ) {
    }

    /**
     * Soft-deletes a batch of assets together with their task/image links and queues
     * detached image files for orphan cleanup in the outbox. The asset root row is
     * locked first (soft delete + version increment), then link rows, matching the
     * row lock order in the transactions spec.
     *
     * @param list<string> $assetIds
     */
    public function deleteBatch(array $assetIds): void
    {
        $this->assetRepository->deleteByIds($assetIds);
        $this->assetTaskLink->detachByAssetIds($assetIds);
        $fileIds = $this->assetImageLink->deleteByAssetIdsReturningFileIds($assetIds);
        $this->fileAssignmentService->detach($fileIds);
    }
}
