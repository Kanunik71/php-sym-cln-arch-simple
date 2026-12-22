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
 * AssetModel mirrors assets row scalars only; image links live behind
 * AssetImageLinkInterface and task links behind AssetTaskLinkInterface.
 */
interface AssetRepositoryInterface
{
    public function save(AssetModel $asset): AssetModel;

    /**
     * Updates an existing asset row; never inserts. A missing row is an error
     * (concurrent delete), so an update cannot resurrect a deleted asset.
     */
    public function update(AssetModel $asset): AssetModel;

    public function findById(string $id): ?AssetModel;

    public function findView(string $id): ?AssetViewModel;

    /** Read model for GetAsset (tasks as TaskLightModel; one query). */
    public function findDetail(string $id): ?AssetDetailModel;

    public function listViewPageByOwnerId(string $ownerId, PaginationModel $pagination): AssetPageModel;

    /** @return list<AssetViewModel> */
    public function listViewsByTaskId(string $taskId): array;

    /** @return list<AssetModel> */
    public function listByOwnerId(string $ownerId): array;

    /**
     * Keyset batch of assets owned by the user, ordered by id ascending.
     *
     * @return list<AssetModel>
     */
    public function listByOwnerIdBatch(string $ownerId, string $cursor, int $limit): array;

    /**
     * Lightweight keyset batch of asset ids owned by the user, ordered by id ascending.
     *
     * @return list<string>
     */
    public function listOwnedIdsBatch(string $ownerId, string $cursor, int $limit): array;

    /**
     * Deletes asset rows by ids. Owned image links must be deleted before
     * calling this method (AssetLifecycleService owns that ordering).
     *
     * @param list<string> $assetIds
     */
    public function deleteByIds(array $assetIds): void;
}
