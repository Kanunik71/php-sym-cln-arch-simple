<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Link;

use App\Application\Port\Asset\AssetImageLinkInterface;
use App\Infrastructure\Persistence\Doctrine\Entity\AssetEntity;
use App\Infrastructure\Persistence\Doctrine\Entity\AssetFileEntity;
use App\Infrastructure\Persistence\Doctrine\Entity\FileEntity;
use App\Infrastructure\Persistence\Doctrine\EntityReferenceAdapter;
use App\Infrastructure\Persistence\Doctrine\Utils\DoctrineUuidUtils;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;
use Symfony\Component\Uid\Uuid;

final readonly class DoctrineAssetImageLink implements AssetImageLinkInterface
{
    private const CHUNK_SIZE = 500;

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

        /** @var list<mixed> $binaryFileIds */
        $binaryFileIds = $connection->fetchFirstColumn(
            $sql,
            ['assetId' => DoctrineUuidUtils::toDatabaseValue($assetId, $platform)],
            ['assetId' => DoctrineUuidUtils::bindingType()],
        );

        return DoctrineUuidUtils::binaryToStringArray($binaryFileIds, $platform);
    }

    public function listImageFileIdsByAssetIds(array $assetIds): array
    {
        $assetIds = array_values(array_unique($assetIds));
        $fileIdsByAssetId = [];

        foreach ($assetIds as $assetId) {
            $fileIdsByAssetId[$assetId] = [];
        }

        if ($assetIds === []) {
            return [];
        }

        $connection = $this->entityManager->getConnection();
        $platform = $connection->getDatabasePlatform();

        foreach (array_chunk($assetIds, self::CHUNK_SIZE) as $chunk) {
            [$placeholders, $params, $types] = DoctrineUuidUtils::expandInList($chunk, $platform, 'assetId');
            $sql = strtr(
                'SELECT {asset_id}, {file_id} FROM {table} WHERE {asset_id} IN ({placeholders}) ORDER BY {asset_id}, {position} ASC',
                [
                    '{asset_id}' => AssetFileEntity::COLUMN_ASSET_ID,
                    '{file_id}' => AssetFileEntity::COLUMN_FILE_ID,
                    '{table}' => AssetFileEntity::TABLE,
                    '{placeholders}' => implode(', ', $placeholders),
                    '{position}' => AssetFileEntity::COLUMN_POSITION,
                ],
            );

            /** @var list<array<string, mixed>> $rows */
            $rows = $connection->fetchAllAssociative($sql, $params, $types);

            foreach ($rows as $row) {
                $assetId = DoctrineUuidUtils::binaryToString($row[AssetFileEntity::COLUMN_ASSET_ID], $platform);
                $fileId = DoctrineUuidUtils::binaryToString($row[AssetFileEntity::COLUMN_FILE_ID], $platform);
                $fileIdsByAssetId[$assetId][] = $fileId;
            }
        }

        return $fileIdsByAssetId;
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

        $asset->getAssetFiles()->clear();

        foreach ($imageFileIds as $position => $fileId) {
            $assetFile = new AssetFileEntity();
            $assetFile
                ->setAsset($asset)
                ->setFile($this->entityReference->getReference(FileEntity::class, Uuid::fromString($fileId)))
                ->setPosition($position);

            $asset->getAssetFiles()->add($assetFile);
        }
    }
}
