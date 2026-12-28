<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Repository;

use App\Application\Enum\File\FileStatusEnum;
use App\Application\Model\File\FileModel;
use App\Application\Port\File\FileLockInterface;
use App\Application\Port\File\FileRepositoryInterface;
use App\Infrastructure\Persistence\Doctrine\DoctrineIdentityMap;
use App\Infrastructure\Persistence\Doctrine\Entity\AssetEntity;
use App\Infrastructure\Persistence\Doctrine\Entity\AssetFileEntity;
use App\Infrastructure\Persistence\Doctrine\Entity\FileEntity;
use App\Infrastructure\Persistence\Doctrine\Mapper\FileMapper;
use App\Infrastructure\Persistence\Doctrine\Query\File\FileEntityFetcher;
use App\Infrastructure\Persistence\Doctrine\Reference\FileReferenceProviderInterface;
use App\Infrastructure\Persistence\Doctrine\Utils\DoctrineUuidUtils;
use App\Shared\Utils\ArrayUtils;
use DateTimeImmutable;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;

final readonly class DoctrineFileRepository implements FileRepositoryInterface, FileLockInterface
{
    /**
     * @param iterable<FileReferenceProviderInterface> $referenceProviders
     */
    public function __construct(
        private EntityManagerInterface $entityManager,
        private FileMapper $fileMapper,
        private FileEntityFetcher $fileEntityFetcher,
        private iterable $referenceProviders,
        private DoctrineIdentityMap $identityMap,
    ) {
    }

    public function save(FileModel $file): FileModel
    {
        $entity = $this->fileEntityFetcher->findById($file->id);

        $entity = $this->fileMapper->toEntity($file, $entity);
        $this->entityManager->persist($entity);

        return $this->fileMapper->toModel($entity);
    }

    public function update(FileModel $file): FileModel
    {
        return $this->save($file);
    }

    public function findById(string $id): ?FileModel
    {
        $entity = $this->fileEntityFetcher->findById($id);

        return $entity !== null ? $this->fileMapper->toModel($entity) : null;
    }

    public function lockForUpdateByIds(array $ids): array
    {
        $ids = ArrayUtils::uniqueSorted($ids);

        return $this->fileMapper->toModelMap($this->fileEntityFetcher->lockForUpdateByIds($ids));
    }

    public function promoteToPermanentByIds(array $fileIds): void
    {
        if ($fileIds === []) {
            return;
        }

        $fileIds = ArrayUtils::uniquePreservingOrder($fileIds);
        $connection = $this->entityManager->getConnection();
        $platform = $connection->getDatabasePlatform();
        [$placeholders, $idParams, $idTypes] = DoctrineUuidUtils::expandInList($fileIds, $platform, 'fileId');

        $sql = strtr(
            'UPDATE {table} SET {status} = :permanent, {updated_at} = :now WHERE {id} IN ({placeholders}) AND {status} = :temporary AND {deleted_at} IS NULL',
            [
                '{table}' => FileEntity::TABLE,
                '{status}' => FileEntity::COLUMN_STATUS,
                '{updated_at}' => FileEntity::COLUMN_UPDATED_AT,
                '{id}' => FileEntity::COLUMN_ID,
                '{deleted_at}' => FileEntity::COLUMN_DELETED_AT,
                '{placeholders}' => implode(', ', $placeholders),
            ],
        );

        $connection->executeStatement(
            $sql,
            [
                'permanent' => FileStatusEnum::Permanent->value,
                'temporary' => FileStatusEnum::Temporary->value,
                'now' => new DateTimeImmutable(),
                ...$idParams,
            ],
            [
                'permanent' => ParameterType::STRING,
                'temporary' => ParameterType::STRING,
                'now' => Types::DATETIME_IMMUTABLE,
                ...$idTypes,
            ],
        );
    }

    public function deleteExpiredTemporaryBatch(DateTimeImmutable $updatedBefore, int $limit): array
    {
        $connection = $this->entityManager->getConnection();

        $sql = strtr(
            <<<'SQL'
                WITH batch AS (
                    SELECT {id}
                    FROM {table}
                    WHERE {status} = :status
                      AND {updated_at} < :updatedBefore
                      AND {deleted_at} IS NULL
                    ORDER BY {updated_at}, {id}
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
                '{deleted_at}' => FileEntity::COLUMN_DELETED_AT,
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

    public function deleteByIdsReturningStorageKeys(array $fileIds): array
    {
        $fileIds = ArrayUtils::uniquePreservingOrder($fileIds);

        if ($fileIds === []) {
            return [];
        }

        $connection = $this->entityManager->getConnection();
        $platform = $connection->getDatabasePlatform();
        [$placeholders, $params, $types] = DoctrineUuidUtils::expandInList($fileIds, $platform, 'deleteFileId');
        $sql = strtr(
            'DELETE FROM {table} WHERE {id} IN ({placeholders}) RETURNING {storage_key}',
            [
                '{table}' => FileEntity::TABLE,
                '{id}' => FileEntity::COLUMN_ID,
                '{placeholders}' => implode(', ', $placeholders),
                '{storage_key}' => FileEntity::COLUMN_STORAGE_KEY,
            ],
        );

        $deletedKeys = $connection->fetchFirstColumn($sql, $params, $types);
        $storageKeys = [];
        foreach ($deletedKeys as $deletedKey) {
            if (!is_string($deletedKey)) {
                throw new LogicException('Expected storage key string from the files table.');
            }

            $storageKeys[] = $deletedKey;
        }

        foreach ($fileIds as $fileId) {
            $this->identityMap->forget(FileEntity::class, $fileId);
        }

        return $storageKeys;
    }

    public function isReferenced(string $fileId): bool
    {
        foreach ($this->referenceProviders as $provider) {
            if ($provider->isReferenced($fileId)) {
                return true;
            }
        }

        return false;
    }

    public function isAttachedToAsset(string $fileId): bool
    {
        $connection = $this->entityManager->getConnection();
        $platform = $connection->getDatabasePlatform();

        $sql = strtr(
            <<<'SQL'
                SELECT 1
                FROM {asset_file} af
                INNER JOIN {assets} a ON a.{asset_pk} = af.{asset_id}
                WHERE af.{file_id} = :fileId
                  AND a.{deleted_at} IS NULL
                LIMIT 1
                SQL,
            [
                '{asset_file}' => AssetFileEntity::TABLE,
                '{asset_pk}' => AssetEntity::COLUMN_ID,
                '{assets}' => AssetEntity::TABLE,
                '{asset_id}' => AssetFileEntity::COLUMN_ASSET_ID,
                '{file_id}' => AssetFileEntity::COLUMN_FILE_ID,
                '{deleted_at}' => AssetEntity::COLUMN_DELETED_AT,
            ],
        );

        $exists = $connection->fetchOne(
            $sql,
            ['fileId' => DoctrineUuidUtils::toDatabaseValue($fileId, $platform)],
            ['fileId' => DoctrineUuidUtils::bindingType()],
        );

        return $exists !== false && $exists !== null;
    }

    public function delete(FileModel $file): void
    {
        $connection = $this->entityManager->getConnection();
        $platform = $connection->getDatabasePlatform();

        $sql = strtr(
            'UPDATE {table} SET {deleted_at} = :deletedAt WHERE {id} = :id AND {deleted_at} IS NULL',
            [
                '{table}' => FileEntity::TABLE,
                '{id}' => FileEntity::COLUMN_ID,
                '{deleted_at}' => FileEntity::COLUMN_DELETED_AT,
            ],
        );

        $connection->executeStatement(
            $sql,
            [
                'deletedAt' => new DateTimeImmutable(),
                'id' => DoctrineUuidUtils::toDatabaseValue($file->id, $platform),
            ],
            [
                'deletedAt' => Types::DATETIME_IMMUTABLE,
                'id' => DoctrineUuidUtils::bindingType(),
            ],
        );

        $this->identityMap->forget(FileEntity::class, $file->id);
    }
}
