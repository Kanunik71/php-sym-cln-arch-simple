<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Relations\Asset;

use App\Infrastructure\Persistence\Doctrine\Entity\AssetEntity;
use App\Infrastructure\Persistence\Doctrine\Relations\DoctrineRelations;
use App\Infrastructure\Persistence\Doctrine\Relations\DoctrineRelationsFactory;
use App\Shared\Utils\UidUtils;

/**
 * Queues read relations required by asset models into DoctrineRelations;
 * callers flush them with DoctrineRelations::load().
 */
final readonly class AssetRelationsLoader
{
    public function __construct(
        private DoctrineRelationsFactory $relationsFactory,
    ) {
    }

    /**
     * @param list<AssetEntity> $assets
     */
    public function prepareView(
        array $assets,
        string $accountId,
        ?DoctrineRelations $relations = null,
    ): DoctrineRelations {
        $relations ??= $this->relationsFactory->create();

        if ($assets === []) {
            return $relations;
        }

        $assetIds = array_map(
            static fn (AssetEntity $asset): string => UidUtils::toString($asset->getId()),
            $assets,
        );
        $ownerIds = array_map(
            static fn (AssetEntity $asset): string => UidUtils::toString($asset->getOwnerId()),
            $assets,
        );

        $relations->users->addIds($ownerIds);
        $relations->assetFiles->addIds($assetIds);
        $relations->assetTasks->addIds($assetIds, $accountId);

        return $relations;
    }

    /**
     * @param list<AssetEntity> $assets
     */
    public function prepareDetail(
        array $assets,
        string $accountId,
        ?DoctrineRelations $relations = null,
    ): DoctrineRelations {
        $relations = $this->prepareView($assets, $accountId, $relations);

        if ($assets === []) {
            return $relations;
        }

        // Detail-only relations go here when AssetDetailModel needs more than AssetViewModel.

        return $relations;
    }
}
