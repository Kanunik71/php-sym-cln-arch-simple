<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Repository;

use App\Application\Enum\File\FileStatusEnum;
use App\Application\Model\File\FileModel;
use App\Application\Port\File\FileLockInterface;
use App\Application\Port\File\FileRepositoryInterface;
use App\Infrastructure\Persistence\Doctrine\DoctrineIdentityMap;
use App\Infrastructure\Persistence\Doctrine\Entity\FileEntity;
use App\Infrastructure\Persistence\Doctrine\Mapper\FileMapper;
use App\Infrastructure\Persistence\Doctrine\Query\File\FileEntityFetcher;
use App\Infrastructure\Persistence\Doctrine\Reference\FileReferenceProviderInterface;
use App\Infrastructure\Persistence\Doctrine\Utils\DoctrineUuidUtils;
use DateTimeImmutable;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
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

    public function findById(string $id): ?FileModel
    {
        $entity = $this->fileEntityFetcher->findById($id);

        return $entity !== null ? $this->fileMapper->toModel($entity) : null;
    }

    public function listByIds(array $ids): array
    {
        $ids = array_values(array_unique($ids));

        return $this->fileMapper->toModelArray($this->fileEntityFetcher->listByIds($ids));
    }

    public function lockForUpdateByIds(array $ids): array
    {
        $ids = array_values(array_unique($ids));
        sort($ids, SORT_STRING);

        return $this->fileMapper->toModelMap($this->fileEntityFetcher->lockForUpdateByIds($ids));
    }

    public function promoteToPermanentByIds(array $fileIds): void
    {
        if ($fileIds === []) {
            return;
        }

        $fileIds = array_values(array_unique($fileIds));
        $connection = $this->entityManager->getConnection();
        $platform = $connection->getDatabasePlatform();
        [$placeholders, $idParams, $idTypes] = DoctrineUuidUtils::expandInList($fileIds, $platform, 'fileId');

        $sql = strtr(
            'UPDATE {table} SET {status} = :permanent, {updated_at} = :now WHERE {id} IN ({placeholders}) AND {status} = :temporary',
            [
                '{table}' => FileEntity::TABLE,
                '{status}' => FileEntity::COLUMN_STATUS,
                '{updated_at}' => FileEntity::COLUMN_UPDATED_AT,
                '{id}' => FileEntity::COLUMN_ID,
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
        $fileIds = array_values(array_unique($fileIds));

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

    public function listByOwnerId(string $ownerId): array
    {
        return $this->fileMapper->toModelArray($this->fileEntityFetcher->listByOwnerId($ownerId));
    }

    public function listOwnedIdsBatch(string $ownerId, string $cursor, int $limit): array
    {
        if ($limit < 1) {
            throw new InvalidArgumentException('Limit must be at least 1.');
        }

        $connection = $this->entityManager->getConnection();
        $platform = $connection->getDatabasePlatform();

        $sql = strtr(
            'SELECT {id} FROM {table} WHERE {owner_id} = :ownerId AND {id} > :cursor ORDER BY {id} ASC LIMIT :limit',
            [
                '{id}' => FileEntity::COLUMN_ID,
                '{table}' => FileEntity::TABLE,
                '{owner_id}' => FileEntity::COLUMN_OWNER_ID,
            ],
        );

        $ids = $connection->fetchFirstColumn(
            $sql,
            [
                'ownerId' => DoctrineUuidUtils::toDatabaseValue($ownerId, $platform),
                'cursor' => DoctrineUuidUtils::toDatabaseValue($cursor, $platform),
                'limit' => $limit,
            ],
            [
                'ownerId' => DoctrineUuidUtils::bindingType(),
                'cursor' => DoctrineUuidUtils::bindingType(),
                'limit' => ParameterType::INTEGER,
            ],
        );

        return DoctrineUuidUtils::binaryToStringArray($ids, $platform);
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
