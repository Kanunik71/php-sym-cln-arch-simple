<?php

declare(strict_types=1);

namespace App\Application\UseCase\Asset\Query;

use App\Application\Exception\Asset\AssetNotFoundException;
use App\Application\Exception\Asset\UnauthorizedAssetAccessException;
use App\Application\Model\Asset\Read\AssetDetailModel;
use App\Application\Policy\Asset\AssetAccessPolicy;
use App\Application\Port\Asset\AssetRepositoryInterface;

final readonly class AssetQueryUseCase
{
    public function __construct(
        private AssetAccessPolicy $assetAccessPolicy,
        private AssetRepositoryInterface $assetRepository,
    ) {
    }

    public function execute(string $userId, string $assetId, string $accountId): AssetDetailModel
    {
        $detail = $this->assetRepository->findDetail($assetId, $accountId)
            ?? throw AssetNotFoundException::forResource($assetId);

        if (!$this->assetAccessPolicy->canAccess($detail->owner->id, $userId)) {
            throw UnauthorizedAssetAccessException::create();
        }

        return $detail;
    }
}
