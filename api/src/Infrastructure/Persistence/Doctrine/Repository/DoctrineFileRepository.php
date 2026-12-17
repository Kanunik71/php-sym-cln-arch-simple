<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Repository;

use App\Application\Enum\File\FileStatusEnum;
use App\Application\Model\File\FileModel;
use App\Application\Port\File\FileRepositoryInterface;
use App\Infrastructure\Persistence\Doctrine\Entity\AssetEntity;
use App\Infrastructure\Persistence\Doctrine\Entity\AssetFileEntity;
use App\Infrastructure\Persistence\Doctrine\Entity\FileEntity;
use App\Infrastructure\Persistence\Doctrine\Entity\UserEntity;
use App\Infrastructure\Persistence\Doctrine\Mapper\FileMapper;
use App\Infrastructure\Persistence\Doctrine\Query\File\FileEntityFetcher;
use App\Infrastructure\Persistence\Doctrine\Utils\DoctrineUuidUtils;
use DateTimeImmutable;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;

final readonly class DoctrineFileRepository implements FileRepositoryInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private FileMapper $fileMapper,
        private FileEntityFetcher $fileEntityFetcher,
    ) {
    }

    public function save(FileModel $file): FileModel
    {
        $entity = $this->fileEntityFetcher->findById($file->id);

        $entity = $this->fileMapper->toEntity($file, $entity);
        $this->entityManager->persist($entity);

        return $this->fileMapper->toModel($entity);
    }

    public function findById(string $id): ?FileModel
    {
        $entity = $this->fileEntityFetcher->findById($id);

        return $entity !== null ? $this->fileMapper->toModel($entity) : null;
    }

    public function listByIds(array $ids): array
    {
        return $this->fileMapper->toModelArray($this->fileEntityFetcher->listByIds($ids));
    }

    public function lockForUpdateByIds(array $ids): array
    {
        $ids = array_values(array_unique($ids));
        sort($ids, SORT_STRING);

        return $this->fileMapper->toModelMap($this->fileEntityFetcher->lockForUpdateByIds($ids));
    }

    public function lockForKeyShareByIds(array $ids): array
    {
        $ids = array_values(array_unique($ids));
        sort($ids, SORT_STRING);

        return $this->fileMapper->toModelMap($this->fileEntityFetcher->lockForKeyShareByIds($ids));
    }

    public function deleteExpiredTemporaryBatch(DateTimeImmutable $updatedBefore, int $limit): array
    {
        if ($limit < 1) {
            throw new LogicException('Batch limit must be at least 1.');
        }

        $connection = $this->entityManager->getConnection();

        $sql = strtr(
            <<<'SQL'
                WITH batch AS (
                    SELECT {id}
                    FROM {table}
                    WHERE {status} = :status
                      AND {updated_at} < :updatedBefore
                    ORDER BY {id}
                    LIMIT :limit
                    FOR UPDATE SKIP LOCKED
                )
                DELETE FROM {table}
                WHERE {id} IN (SELECT {id} FROM batch)
                RETURNING {storage_key}
                SQL,
            [
                '{id}' => FileEntity::COLUMN_ID,
                '{table}' => FileEntity::TABLE,
                '{status}' => FileEntity::COLUMN_STATUS,
                '{updated_at}' => FileEntity::COLUMN_UPDATED_AT,
                '{storage_key}' => FileEntity::COLUMN_STORAGE_KEY,
            ],
        );

        $keys = $connection->fetchFirstColumn(
            $sql,
            [
                'status' => FileStatusEnum::Temporary->value,
                'updatedBefore' => $updatedBefore,
                'limit' => $limit,
            ],
            [
                'status' => ParameterType::STRING,
                'updatedBefore' => Types::DATETIME_IMMUTABLE,
                'limit' => ParameterType::INTEGER,
            ],
        );

        $storageKeys = [];
        foreach ($keys as $key) {
            if (!is_string($key)) {
                throw new LogicException('Expected storage key string from the files table.');
            }

            $storageKeys[] = $key;
        }

        return $storageKeys;
    }

    public function isReferenced(
        string $fileId,
        ?string $excludeAssetId = null,
        ?string $excludeOwnerId = null,
        ?string $excludeUserId = null,
    ): bool {
        $connection = $this->entityManager->getConnection();
        $platform = $connection->getDatabasePlatform();

        $sql = strtr(
            <<<'SQL'
                SELECT 1 FROM {asset_file} af
                INNER JOIN {assets} a ON a.{asset_pk} = af.{af_asset_id}
                WHERE af.{file_id} = :fileIdAsset {exclude_asset} {exclude_owner}
                UNION ALL
                SELECT 1 FROM {users} u
                WHERE u.{avatar_file_id} = :fileIdUser {exclude_user}
                LIMIT 1
                SQL,
            [
                '{asset_file}' => AssetFileEntity::TABLE,
                '{assets}' => AssetEntity::TABLE,
                '{asset_pk}' => AssetEntity::COLUMN_ID,
                '{af_asset_id}' => AssetFileEntity::COLUMN_ASSET_ID,
                '{file_id}' => AssetFileEntity::COLUMN_FILE_ID,
                '{users}' => UserEntity::TABLE,
                '{avatar_file_id}' => UserEntity::COLUMN_AVATAR_FILE_ID,
                '{exclude_asset}' => $excludeAssetId !== null
                    ? 'AND af.'.AssetFileEntity::COLUMN_ASSET_ID.' <> :excludeAssetId'
                    : '',
                '{exclude_owner}' => $excludeOwnerId !== null
                    ? 'AND a.'.AssetEntity::COLUMN_OWNER_ID.' <> :excludeOwnerId'
                    : '',
                '{exclude_user}' => $excludeUserId !== null
                    ? 'AND u.'.UserEntity::COLUMN_ID.' <> :excludeUserId'
                    : '',
            ],
        );

        $params = [
            'fileIdAsset' => DoctrineUuidUtils::toDatabaseValue($fileId, $platform),
            'fileIdUser' => DoctrineUuidUtils::toDatabaseValue($fileId, $platform),
        ];
        $types = [
            'fileIdAsset' => DoctrineUuidUtils::bindingType(),
            'fileIdUser' => DoctrineUuidUtils::bindingType(),
        ];

        if ($excludeAssetId !== null) {
            $params['excludeAssetId'] = DoctrineUuidUtils::toDatabaseValue($excludeAssetId, $platform);
            $types['excludeAssetId'] = DoctrineUuidUtils::bindingType();
        }

        if ($excludeOwnerId !== null) {
            $params['excludeOwnerId'] = DoctrineUuidUtils::toDatabaseValue($excludeOwnerId, $platform);
            $types['excludeOwnerId'] = DoctrineUuidUtils::bindingType();
        }

        if ($excludeUserId !== null) {
            $params['excludeUserId'] = DoctrineUuidUtils::toDatabaseValue($excludeUserId, $platform);
            $types['excludeUserId'] = DoctrineUuidUtils::bindingType();
        }

        $exists = $connection->fetchOne($sql, $params, $types);

        return $exists !== false && $exists !== null;
    }

    public function listByOwnerId(string $ownerId): array
    {
        return $this->fileMapper->toModelArray($this->fileEntityFetcher->listByOwnerId($ownerId));
    }

    public function delete(FileModel $file): void
    {
        $entity = $this->fileEntityFetcher->findById($file->id);

        if ($entity === null) {
            return;
        }

        $this->entityManager->remove($entity);
    }
}
