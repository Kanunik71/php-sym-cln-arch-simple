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

    /** @return list<string> */
    public function listFileIds(string $assetId): array;

    /**
     * Pessimistic row lock FOR UPDATE inside the current transaction: the
     * asset is about to be modified/deleted. Conflicting writers wait until
     * commit/rollback. Missing ids are absent from the result map.
     *
     * @param list<string> $ids
     *
     * @return array<string, AssetModel> map keyed by asset id
     */
    public function lockForUpdateByIds(array $ids): array;

    /**
     * Pessimistic key-share row lock FOR KEY SHARE inside the current
     * transaction: the asset is only referenced; ordinary updates are not
     * blocked, but delete/PK update waits. Missing ids are absent from the
     * result map.
     *
     * @param list<string> $ids
     *
     * @return array<string, AssetModel> map keyed by asset id
     */
    public function lockForKeyShareByIds(array $ids): array;

    public function delete(AssetModel $asset): void;
}
