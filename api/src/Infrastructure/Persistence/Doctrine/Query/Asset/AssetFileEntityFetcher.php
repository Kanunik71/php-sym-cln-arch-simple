<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Query\Asset;

use App\Infrastructure\Persistence\Doctrine\Entity\AssetFileEntity;
use App\Infrastructure\Persistence\Doctrine\Utils\DoctrineUuidUtils;
use App\Shared\Utils\ArrayUtils;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Loads AssetFileEntity link rows by owning asset ids in one query.
 */
final readonly class AssetFileEntityFetcher
{
    private const ALIAS = 'af';

    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @param list<string> $assetIds
     *
     * @return array<string, list<AssetFileEntity>>
     */
    public function listByAssetIds(array $assetIds): array
    {
        if ($assetIds === []) {
            return [];
        }

        $assetIds = ArrayUtils::uniquePreservingOrder($assetIds);

        $qb = $this->entityManager->createQueryBuilder()
            ->select(self::ALIAS.', IDENTITY('.self::ALIAS.'.'.AssetFileEntity::FIELD_ASSET.') AS assetId')
            ->from(AssetFileEntity::class, self::ALIAS)
            ->andWhere('IDENTITY('.self::ALIAS.'.'.AssetFileEntity::FIELD_ASSET.') IN (:assetIds)')
            ->orderBy(self::ALIAS.'.'.AssetFileEntity::FIELD_POSITION, 'ASC')
            ->setParameter('assetIds', $assetIds, ArrayParameterType::STRING);

        /** @var list<array{0: AssetFileEntity, assetId: mixed}> $rows */
        $rows = $qb->getQuery()->getResult();

        $platform = $this->entityManager->getConnection()->getDatabasePlatform();
        $filesByAssetId = [];

        foreach ($rows as $row) {
            $assetId = DoctrineUuidUtils::binaryToString($row['assetId'], $platform);
            $filesByAssetId[$assetId][] = $row[0];
        }

        return $filesByAssetId;
    }
}
