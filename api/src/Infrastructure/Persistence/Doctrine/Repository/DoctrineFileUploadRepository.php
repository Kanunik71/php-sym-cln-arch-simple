<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Repository;

use App\Application\Enum\File\FileUploadStatusEnum;
use App\Application\Model\File\FileUploadCleanupItemModel;
use App\Application\Model\File\FileUploadModel;
use App\Application\Port\File\FileUploadLockInterface;
use App\Application\Port\File\FileUploadRepositoryInterface;
use App\Infrastructure\Persistence\Doctrine\Entity\FileUploadEntity;
use App\Infrastructure\Persistence\Doctrine\Mapper\FileUploadCleanupItemMapper;
use App\Infrastructure\Persistence\Doctrine\Mapper\FileUploadMapper;
use App\Infrastructure\Persistence\Doctrine\Query\File\FileUploadEntityFetcher;
use App\Infrastructure\Persistence\Doctrine\Utils\DoctrineUuidUtils;
use App\Shared\Utils\ArrayUtils;
use DateTimeImmutable;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;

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
        $ids = ArrayUtils::uniqueSorted($ids);

        return $this->uploadMapper->toModelMap($this->uploadEntityFetcher->lockForUpdateByIds($ids));
    }

    public function deleteExpiredBatch(
        DateTimeImmutable $now,
        DateTimeImmutable $staleBefore,
        DateTimeImmutable $completedBefore,
        int $limit,
    ): array {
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

    public function deleteByAccountId(string $accountId): array
    {
        return $this->deleteBy(
            '{account_id} = :accountId',
            ['accountId' => $accountId],
            ['accountId' => DoctrineUuidUtils::bindingType()],
        );
    }

    public function deleteByOwnerIdAndAccount(string $ownerId, string $accountId): array
    {
        return $this->deleteBy(
            '{owner_id} = :ownerId AND {account_id} = :accountId',
            ['ownerId' => $ownerId, 'accountId' => $accountId],
            ['ownerId' => DoctrineUuidUtils::bindingType(), 'accountId' => DoctrineUuidUtils::bindingType()],
        );
    }

    public function deleteByOwnerId(string $ownerId): array
    {
        return $this->deleteBy(
            '{owner_id} = :ownerId',
            ['ownerId' => $ownerId],
            ['ownerId' => DoctrineUuidUtils::bindingType()],
        );
    }

    /**
     * @param array<string, string>        $uuidParams
     * @param array<string, ParameterType> $types
     *
     * @return list<FileUploadCleanupItemModel>
     */
    private function deleteBy(string $where, array $uuidParams, array $types): array
    {
        $connection = $this->entityManager->getConnection();
        $platform = $connection->getDatabasePlatform();

        $bound = [];
        $boundTypes = [];

        foreach ($uuidParams as $name => $value) {
            $bound[$name] = DoctrineUuidUtils::toDatabaseValue($value, $platform);
            $boundTypes[$name] = $types[$name];
        }

        $sql = strtr(
            'DELETE FROM {table} WHERE {status} <> :completed AND ('.$where.') RETURNING {id}, {status}, {staging_key}',
            [
                '{table}' => FileUploadEntity::TABLE,
                '{id}' => FileUploadEntity::COLUMN_ID,
                '{status}' => FileUploadEntity::COLUMN_STATUS,
                '{staging_key}' => FileUploadEntity::COLUMN_STAGING_KEY,
                '{account_id}' => FileUploadEntity::COLUMN_ACCOUNT_ID,
                '{owner_id}' => FileUploadEntity::COLUMN_OWNER_ID,
            ],
        );

        // Completed upload sessions are upload candidates: they are removed by
        // the TTL cleanup or account/user retention together with their file rows.
        $bound['completed'] = FileUploadStatusEnum::Completed->value;
        $boundTypes['completed'] = ParameterType::STRING;

        /** @var list<array<string, mixed>> $rows */
        $rows = $connection->fetchAllAssociative($sql, $bound, $boundTypes);

        return $this->cleanupItemMapper->toModels($rows, $platform);
    }
}
