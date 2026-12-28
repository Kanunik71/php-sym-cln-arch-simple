<?php

declare(strict_types=1);

namespace App\Application\Port\Asset;

use App\Application\Model\Asset\AssetModel;
use App\Application\Model\Asset\Read\AssetDetailModel;
use App\Application\Model\Asset\Read\AssetPageModel;
use App\Application\Model\Asset\Read\AssetViewModel;
use App\Application\Model\Common\PaginationModel;

interface AssetRepositoryInterface
{
    public function save(AssetModel $asset): AssetModel;

    public function update(AssetModel $asset): AssetModel;

    public function findById(string $id, string $accountId): ?AssetModel;

    public function findView(string $id, string $accountId): ?AssetViewModel;

    public function findDetail(string $id, string $accountId): ?AssetDetailModel;

    public function listViewPageByOwnerId(string $accountId, string $ownerId, PaginationModel $pagination): AssetPageModel;

    /** @return list<AssetViewModel> */
    public function listViewsByTaskId(string $taskId, string $accountId): array;

    /** @return list<AssetModel> */
    public function listByOwnerId(string $accountId, string $ownerId): array;

    /**
     * @param list<string> $assetIds
     */
    public function deleteByIds(array $assetIds): void;
}
