<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Repository;

use App\Application\Model\File\FileModel;
use App\Application\Port\File\FileLockInterface;
use App\Application\Port\File\FileRepositoryInterface;
use App\Infrastructure\Persistence\Doctrine\DoctrineIdentityMap;
use App\Infrastructure\Persistence\Doctrine\Entity\FileEntity;
use App\Infrastructure\Persistence\Doctrine\Mapper\FileMapper;
use App\Infrastructure\Persistence\Doctrine\Query\File\FileEntityFetcher;
use App\Infrastructure\Persistence\Doctrine\Reference\FileReferenceProviderInterface;
use App\Infrastructure\Persistence\Doctrine\Utils\DoctrineUuidUtils;
use App\Shared\Utils\ArrayUtils;
use DateTimeImmutable;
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

    public function listByIds(array $ids): array
    {
        return $this->fileMapper->toModelArray($this->fileEntityFetcher->listByIds($ids));
    }

    public function lockForUpdateByIds(array $ids): array
    {
        $ids = ArrayUtils::uniqueSorted($ids);

        return $this->fileMapper->toModelMap($this->fileEntityFetcher->lockForUpdateByIds($ids));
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
            'DELETE FROM {table} WHERE {id} IN ({placeholders}) AND {deleted_at} IS NULL RETURNING {storage_key}',
            [
                '{table}' => FileEntity::TABLE,
                '{id}' => FileEntity::COLUMN_ID,
                '{deleted_at}' => FileEntity::COLUMN_DELETED_AT,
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
