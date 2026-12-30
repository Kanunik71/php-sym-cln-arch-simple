<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Link;

use App\Application\Port\Asset\AssetImageLinkInterface;
use App\Infrastructure\Persistence\Doctrine\Entity\AssetEntity;
use App\Infrastructure\Persistence\Doctrine\Entity\AssetFileEntity;
use App\Infrastructure\Persistence\Doctrine\Entity\FileEntity;
use App\Infrastructure\Persistence\Doctrine\EntityReferenceAdapter;
use App\Infrastructure\Persistence\Doctrine\Utils\DoctrineUuidUtils;
use App\Shared\Utils\ArrayUtils;
use App\Shared\Utils\UidUtils;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;
use Symfony\Component\Uid\Uuid;

final readonly class DoctrineAssetImageLink implements AssetImageLinkInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private EntityReferenceAdapter $entityReference,
    ) {
    }

    public function listImageFileIds(string $assetId): array
    {
        $connection = $this->entityManager->getConnection();
        $platform = $connection->getDatabasePlatform();

        $sql = strtr(
            'SELECT {file_id} FROM {table} WHERE {asset_id} = :assetId ORDER BY {position} ASC',
            [
                '{file_id}' => AssetFileEntity::COLUMN_FILE_ID,
                '{table}' => AssetFileEntity::TABLE,
                '{asset_id}' => AssetFileEntity::COLUMN_ASSET_ID,
                '{position}' => AssetFileEntity::COLUMN_POSITION,
            ],
        );

        $binaryFileIds = $connection->fetchFirstColumn(
            $sql,
            ['assetId' => DoctrineUuidUtils::toDatabaseValue($assetId, $platform)],
            ['assetId' => DoctrineUuidUtils::bindingType()],
        );

        return DoctrineUuidUtils::binaryToStringArray($binaryFileIds, $platform);
    }

    public function deleteByAssetIdsReturningFileIds(array $assetIds): array
    {
        $assetIds = ArrayUtils::uniquePreservingOrder($assetIds);

        if ($assetIds === []) {
            return [];
        }

        $connection = $this->entityManager->getConnection();
        $platform = $connection->getDatabasePlatform();
        [$placeholders, $params, $types] = DoctrineUuidUtils::expandInList($assetIds, $platform, 'deleteAssetId');

        $sql = strtr(
            'DELETE FROM {table} WHERE {asset_id} IN ({placeholders}) RETURNING {file_id}',
            [
                '{table}' => AssetFileEntity::TABLE,
                '{asset_id}' => AssetFileEntity::COLUMN_ASSET_ID,
                '{file_id}' => AssetFileEntity::COLUMN_FILE_ID,
                '{placeholders}' => implode(', ', $placeholders),
            ],
        );

        $fileIds = $connection->fetchFirstColumn($sql, $params, $types);

        return ArrayUtils::uniquePreservingOrder(DoctrineUuidUtils::binaryToStringArray($fileIds, $platform));
    }

    public function deleteOrphanedBatch(int $limit): array
    {
        $connection = $this->entityManager->getConnection();
        $platform = $connection->getDatabasePlatform();

        $sql = strtr(
            <<<'SQL'
                WITH batch AS (
                    SELECT af.{asset_id}, af.{file_id}
                    FROM {asset_file} af
                    WHERE NOT EXISTS (
                            SELECT 1 FROM {assets} a
                            WHERE a.{asset_pk} = af.{asset_id} AND a.{asset_deleted_at} IS NULL
                        )
                       OR NOT EXISTS (
                            SELECT 1 FROM {files} f
                            WHERE f.{file_pk} = af.{file_id} AND f.{file_deleted_at} IS NULL
                        )
                    ORDER BY af.{asset_id}, af.{file_id}
                    LIMIT :limit
                    FOR UPDATE SKIP LOCKED
                )
                DELETE FROM {asset_file} af
                USING batch b
                WHERE af.{asset_id} = b.{asset_id}
                  AND af.{file_id} = b.{file_id}
                RETURNING af.{file_id}
                SQL,
            [
                '{asset_file}' => AssetFileEntity::TABLE,
                '{asset_id}' => AssetFileEntity::COLUMN_ASSET_ID,
                '{file_id}' => AssetFileEntity::COLUMN_FILE_ID,
                '{assets}' => AssetEntity::TABLE,
                '{asset_pk}' => AssetEntity::COLUMN_ID,
                '{asset_deleted_at}' => AssetEntity::COLUMN_DELETED_AT,
                '{files}' => FileEntity::TABLE,
                '{file_pk}' => FileEntity::COLUMN_ID,
                '{file_deleted_at}' => FileEntity::COLUMN_DELETED_AT,
            ],
        );

        $binaryIds = $connection->fetchFirstColumn($sql, ['limit' => $limit], ['limit' => ParameterType::INTEGER]);

        return DoctrineUuidUtils::binaryToStringArray($binaryIds, $platform);
    }

    public function replace(string $assetId, array $imageFileIds): array
    {
        $asset = $this->entityManager->find(AssetEntity::class, Uuid::fromString($assetId));

        if ($asset === null) {
            throw new LogicException(sprintf('Asset "%s" not found for image link replacement.', $assetId));
        }

        /** @var array<string, int> $desiredPositions */
        $desiredPositions = [];

        foreach ($imageFileIds as $position => $fileId) {
            $desiredPositions[$fileId] = $position;
        }

        /** @var array<string, AssetFileEntity> $existingByFileId */
        $existingByFileId = [];

        foreach ($asset->getAssetFiles() as $assetFile) {
            $existingByFileId[UidUtils::toString($assetFile->getFileId())] = $assetFile;
        }

        $removedFileIds = [];

        foreach ($existingByFileId as $fileId => $assetFile) {
            if (!isset($desiredPositions[$fileId])) {
                $removedFileIds[] = $fileId;
                $asset->getAssetFiles()->removeElement($assetFile);
                $this->entityManager->remove($assetFile);
            }
        }

        foreach ($desiredPositions as $fileId => $position) {
            $assetFile = $existingByFileId[$fileId] ?? null;

            if ($assetFile === null) {
                $assetFile = (new AssetFileEntity())
                    ->setAsset($asset)
                    ->setFile($this->entityReference->getReference(FileEntity::class, Uuid::fromString($fileId)));
                $asset->getAssetFiles()->add($assetFile);
            }

            $assetFile->setPosition($position);
        }

        return ArrayUtils::uniquePreservingOrder($removedFileIds);
    }
}
