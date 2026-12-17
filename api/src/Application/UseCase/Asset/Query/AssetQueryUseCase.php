<?php

declare(strict_types=1);

namespace App\Application\UseCase\Asset\Query;

use App\Application\Exception\Asset\AssetNotFoundException;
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

    public function execute(string $userId, string $assetId): AssetDetailModel
    {
        $detail = $this->assetRepository->findDetail($assetId) ?? throw AssetNotFoundException::forResource($assetId);

        $this->assetAccessPolicy->assertOwner($detail->ownerId, $userId);

        return $detail;
    }
}
