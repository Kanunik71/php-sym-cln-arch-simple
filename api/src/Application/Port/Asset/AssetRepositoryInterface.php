<?php

declare(strict_types=1);

namespace App\Application\Port\Asset;

use App\Application\Model\Asset\AssetModel;
use App\Application\Model\Asset\Read\AssetDetailModel;
use App\Application\Model\Asset\Read\AssetPageModel;
use App\Application\Model\Asset\Read\AssetViewModel;
use App\Application\Model\Common\PaginationModel;

/**
 * Asset aggregate persistence.
 *
 * AssetModel mirrors assets row scalars only; image files are owned children
 * passed on save. Task links are a separate association — see AssetTaskLinkInterface.
 */
interface AssetRepositoryInterface
{
    /**
     * @param list<string>|null $imageFileIds null = leave existing files unchanged
     */
    public function save(AssetModel $asset, ?array $imageFileIds = null): AssetModel;

    public function findById(string $id): ?AssetModel;

    public function findView(string $id): ?AssetViewModel;

    /** Read model for GetAsset (tasks as TaskLightModel; one query). */
    public function findDetail(string $id): ?AssetDetailModel;

    public function listViewPageByOwnerId(string $ownerId, PaginationModel $pagination): AssetPageModel;

    /** @return list<AssetViewModel> */
    public function listViewsByTaskId(string $taskId): array;

    /** @return list<AssetModel> */
    public function listByOwnerId(string $ownerId): array;

    /** @return list<string> */
    public function listImageFileIds(string $assetId): array;

    public function delete(AssetModel $asset): void;
}
