<?php

declare(strict_types=1);

namespace App\Application\UseCase\Asset\Query;

use App\Application\Model\Asset\Read\AssetPageModel;
use App\Application\Model\Common\PaginationModel;
use App\Application\Port\Asset\AssetRepositoryInterface;

final readonly class AssetListQueryUseCase
{
    public function __construct(
        private AssetRepositoryInterface $assetRepository,
    ) {
    }

    public function execute(string $userId, string $accountId, PaginationModel $pagination): AssetPageModel
    {
        return $this->assetRepository->listViewPageByOwnerId($accountId, $userId, $pagination);
    }
}
