<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Repository;

use App\Application\Enum\File\FileUploadStatusEnum;
use App\Application\Model\File\FileUploadModel;
use App\Application\Port\File\FileUploadLockInterface;
use App\Application\Port\File\FileUploadRepositoryInterface;
use App\Infrastructure\Persistence\Doctrine\Entity\FileUploadEntity;
use App\Infrastructure\Persistence\Doctrine\Mapper\FileUploadCleanupItemMapper;
use App\Infrastructure\Persistence\Doctrine\Mapper\FileUploadMapper;
use App\Infrastructure\Persistence\Doctrine\Query\File\FileUploadEntityFetcher;
use App\Infrastructure\Persistence\Doctrine\Utils\DoctrineUuidUtils;
use DateTimeImmutable;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;

final readonly class DoctrineFileUploadRepository implements FileUploadRepositoryInterface, FileUploadLockInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private FileUploadMapper $uploadMapper,
        private FileUploadEntityFetcher $uploadEntityFetcher,
        private FileUploadCleanupItemMapper $cleanupItemMapper,
    ) {
    }

    public function save(FileUploadModel $upload): FileUploadModel
    {
        $entity = $this->uploadEntityFetcher->findById($upload->id);

        $entity = $this->uploadMapper->toEntity($upload, $entity);
        $this->entityManager->persist($entity);

        return $this->uploadMapper->toModel($entity);
    }

    public function findById(string $id): ?FileUploadModel
    {
        $entity = $this->uploadEntityFetcher->findById($id);

        return $entity !== null ? $this->uploadMapper->toModel($entity) : null;
    }

    public function lockForUpdateByIds(array $ids): array
    {
        $ids = array_values(array_unique($ids));
        sort($ids, SORT_STRING);

        return $this->uploadMapper->toModelMap($this->uploadEntityFetcher->lockForUpdateByIds($ids));
    }

    public function deleteByOwnerIdBatch(string $ownerId, int $limit): array
    {
        if ($limit < 1) {
            throw new LogicException('Batch limit must be at least 1.');
        }

        $connection = $this->entityManager->getConnection();
        $platform = $connection->getDatabasePlatform();

        $sql = strtr(
            <<<'SQL'
                WITH batch AS (
                    SELECT {id}
                    FROM {table}
                    WHERE {owner_id} = :ownerId
                    ORDER BY {expires_at}, {id}
                    LIMIT :limit
                    FOR UPDATE SKIP LOCKED
                )
                DELETE FROM {table}
                WHERE {id} IN (SELECT {id} FROM batch)
                RETURNING {id}, {status}, {staging_key}
                SQL,
            [
                '{id}' => FileUploadEntity::COLUMN_ID,
                '{table}' => FileUploadEntity::TABLE,
                '{owner_id}' => FileUploadEntity::COLUMN_OWNER_ID,
                '{expires_at}' => FileUploadEntity::COLUMN_EXPIRES_AT,
                '{status}' => FileUploadEntity::COLUMN_STATUS,
                '{staging_key}' => FileUploadEntity::COLUMN_STAGING_KEY,
            ],
        );

        /** @var list<array<string, mixed>> $rows */
        $rows = $connection->fetchAllAssociative(
            $sql,
            [
                'ownerId' => DoctrineUuidUtils::toDatabaseValue($ownerId, $platform),
                'limit' => $limit,
            ],
            [
                'ownerId' => DoctrineUuidUtils::bindingType(),
                'limit' => ParameterType::INTEGER,
            ],
        );

        return $this->cleanupItemMapper->toModels($rows, $platform);
    }

    public function deleteExpiredBatch(
        DateTimeImmutable $now,
        DateTimeImmutable $staleBefore,
        DateTimeImmutable $completedBefore,
        int $limit,
    ): array {
        if ($limit < 1) {
            throw new LogicException('Batch limit must be at least 1.');
        }

        $connection = $this->entityManager->getConnection();
        $platform = $connection->getDatabasePlatform();

        $sql = strtr(
            <<<'SQL'
                WITH batch AS (
                    SELECT {id}
                    FROM {table}
                    WHERE ({status} IN (:pending, :failed) AND {expires_at} <= :now)
                       OR ({status} = :confirming AND {updated_at} < :staleBefore)
                       OR ({status} = :completed AND {updated_at} < :completedBefore)
                    ORDER BY {expires_at}, {id}
                    LIMIT :limit
                    FOR UPDATE SKIP LOCKED
                )
                DELETE FROM {table}
                WHERE {id} IN (SELECT {id} FROM batch)
                RETURNING {id}, {status}, {staging_key}
                SQL,
            [
                '{id}' => FileUploadEntity::COLUMN_ID,
                '{table}' => FileUploadEntity::TABLE,
                '{status}' => FileUploadEntity::COLUMN_STATUS,
                '{expires_at}' => FileUploadEntity::COLUMN_EXPIRES_AT,
                '{updated_at}' => FileUploadEntity::COLUMN_UPDATED_AT,
                '{staging_key}' => FileUploadEntity::COLUMN_STAGING_KEY,
            ],
        );

        /** @var list<array<string, mixed>> $rows */
        $rows = $connection->fetchAllAssociative(
            $sql,
            [
                'pending' => FileUploadStatusEnum::Pending->value,
                'failed' => FileUploadStatusEnum::Failed->value,
                'confirming' => FileUploadStatusEnum::Confirming->value,
                'completed' => FileUploadStatusEnum::Completed->value,
                'now' => $now,
                'staleBefore' => $staleBefore,
                'completedBefore' => $completedBefore,
                'limit' => $limit,
            ],
            [
                'pending' => ParameterType::STRING,
                'failed' => ParameterType::STRING,
                'confirming' => ParameterType::STRING,
                'completed' => ParameterType::STRING,
                'now' => Types::DATETIME_IMMUTABLE,
                'staleBefore' => Types::DATETIME_IMMUTABLE,
                'completedBefore' => Types::DATETIME_IMMUTABLE,
                'limit' => ParameterType::INTEGER,
            ],
        );

        return $this->cleanupItemMapper->toModels($rows, $platform);
    }
}
