<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Reference;

use App\Infrastructure\Persistence\Doctrine\Entity\AssetEntity;
use App\Infrastructure\Persistence\Doctrine\Entity\AssetFileEntity;
use App\Infrastructure\Persistence\Doctrine\Utils\DoctrineUuidUtils;
use Doctrine\ORM\EntityManagerInterface;

final readonly class AssetFileReferenceProvider implements FileReferenceProviderInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function isReferenced(string $fileId): bool
    {
        $connection = $this->entityManager->getConnection();
        $platform = $connection->getDatabasePlatform();

        $sql = strtr(
            <<<'SQL'
                SELECT 1
                FROM {asset_file} af
                INNER JOIN {assets} a ON a.{asset_pk} = af.{asset_id}
                WHERE af.{file_id} = :fileId
                  AND a.{asset_deleted_at} IS NULL
                LIMIT 1
                SQL,
            [
                '{asset_file}' => AssetFileEntity::TABLE,
                '{file_id}' => AssetFileEntity::COLUMN_FILE_ID,
                '{assets}' => AssetEntity::TABLE,
                '{asset_pk}' => AssetEntity::COLUMN_ID,
                '{asset_id}' => AssetFileEntity::COLUMN_ASSET_ID,
                '{asset_deleted_at}' => AssetEntity::COLUMN_DELETED_AT,
            ],
        );

        $exists = $connection->fetchOne(
            $sql,
            ['fileId' => DoctrineUuidUtils::toDatabaseValue($fileId, $platform)],
            ['fileId' => DoctrineUuidUtils::bindingType()],
        );

        return $exists !== false && $exists !== null;
    }
}
