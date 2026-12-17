<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Reference;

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
            'SELECT 1 FROM {asset_file} af WHERE af.{file_id} = :fileId LIMIT 1',
            [
                '{asset_file}' => AssetFileEntity::TABLE,
                '{file_id}' => AssetFileEntity::COLUMN_FILE_ID,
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
