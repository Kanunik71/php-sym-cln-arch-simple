<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Link;

use App\Application\Port\Asset\AssetImageLinkInterface;
use App\Infrastructure\Persistence\Doctrine\Entity\AssetEntity;
use App\Infrastructure\Persistence\Doctrine\Entity\AssetFileEntity;
use App\Infrastructure\Persistence\Doctrine\Entity\FileEntity;
use App\Infrastructure\Persistence\Doctrine\EntityReferenceAdapter;
use App\Infrastructure\Persistence\Doctrine\Utils\DoctrineUuidUtils;
use App\Shared\Utils\UidUtils;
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
        $assetIds = array_values(array_unique($assetIds));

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

        return array_values(array_unique(DoctrineUuidUtils::binaryToStringArray($fileIds, $platform)));
    }

    public function replace(string $assetId, array $imageFileIds): void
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

        foreach ($existingByFileId as $fileId => $assetFile) {
            if (!isset($desiredPositions[$fileId])) {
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
    }
}
