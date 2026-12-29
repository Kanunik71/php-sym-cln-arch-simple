<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Repository;

use App\Application\Enum\File\FileUploadStatusEnum;
use App\Application\Model\File\FileModel;
use App\Application\Model\Retention\Read\RetentionPurgeResultModel;
use App\Application\Port\Retention\RetentionRepositoryInterface;
use App\Infrastructure\Persistence\Doctrine\Entity\AccountEntity;
use App\Infrastructure\Persistence\Doctrine\Entity\AccountUserEntity;
use App\Infrastructure\Persistence\Doctrine\Entity\AssetEntity;
use App\Infrastructure\Persistence\Doctrine\Entity\AssetFileEntity;
use App\Infrastructure\Persistence\Doctrine\Entity\FileEntity;
use App\Infrastructure\Persistence\Doctrine\Entity\FileUploadEntity;
use App\Infrastructure\Persistence\Doctrine\Entity\RefreshTokenEntity;
use App\Infrastructure\Persistence\Doctrine\Entity\TaskEntity;
use App\Infrastructure\Persistence\Doctrine\Entity\TaskGroupEntity;
use App\Infrastructure\Persistence\Doctrine\Entity\TaskUserEntity;
use App\Infrastructure\Persistence\Doctrine\Entity\UserEntity;
use App\Infrastructure\Persistence\Doctrine\Entity\UserNotificationPreferencesEntity;
use App\Infrastructure\Persistence\Doctrine\Utils\DoctrineUuidUtils;
use App\Shared\Utils\ArrayUtils;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;

/**
 * Raw DBAL physical purge of soft-deleted rows for the retention job. Repairs
 * run inside the caller's transaction; no FK/cascade is relied upon.
 */
final readonly class DoctrineRetentionRepository implements RetentionRepositoryInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function listExpiredAccountIds(string $cursor, int $limit, DateTimeImmutable $deletedBefore): array
    {
        return $this->listExpiredIds(
            AccountEntity::TABLE,
            AccountEntity::COLUMN_ID,
            AccountEntity::COLUMN_DELETED_AT,
            $cursor,
            $limit,
            $deletedBefore,
        );
    }

    public function purgeAccount(string $accountId): RetentionPurgeResultModel
    {
        $connection = $this->entityManager->getConnection();
        $platform = $connection->getDatabasePlatform();
        $params = ['accountId' => DoctrineUuidUtils::toDatabaseValue($accountId, $platform)];
        $types = ['accountId' => DoctrineUuidUtils::bindingType()];
        $purged = 0;
        $storageKeys = [];

        $purged += $this->executeStatement(
            $connection,
            strtr(
                <<<'SQL'
                    DELETE FROM {task_users}
                    WHERE {task_user_task_id} IN (
                        SELECT {task_id} FROM {tasks} WHERE {task_account_id} = :accountId
                    )
                    SQL,
                [
                    '{task_users}' => TaskUserEntity::TABLE,
                    '{task_user_task_id}' => TaskUserEntity::COLUMN_TASK_ID,
                    '{task_id}' => TaskEntity::COLUMN_ID,
                    '{tasks}' => TaskEntity::TABLE,
                    '{task_account_id}' => TaskEntity::COLUMN_ACCOUNT_ID,
                ],
            ),
            $params,
            $types,
        );

        $deletedAssetFileIds = $connection->fetchFirstColumn(
            strtr(
                <<<'SQL'
                    DELETE FROM {asset_file}
                    WHERE {asset_file_asset_id} IN (
                            SELECT {asset_id} FROM {assets} WHERE {asset_account_id} = :assetAccountId
                        )
                    RETURNING {asset_file_file_id}
                    SQL,
                [
                    '{asset_file}' => AssetFileEntity::TABLE,
                    '{asset_file_asset_id}' => AssetFileEntity::COLUMN_ASSET_ID,
                    '{asset_file_file_id}' => AssetFileEntity::COLUMN_FILE_ID,
                    '{asset_id}' => AssetEntity::COLUMN_ID,
                    '{asset_account_id}' => AssetEntity::COLUMN_ACCOUNT_ID,
                    '{assets}' => AssetEntity::TABLE,
                ],
            ),
            ['assetAccountId' => $params['accountId']],
            ['assetAccountId' => $types['accountId']],
        );
        $purged += count($deletedAssetFileIds);
        $candidateFileIds = DoctrineUuidUtils::binaryToStringArray($deletedAssetFileIds, $platform);

        $purged += $this->executeStatement(
            $connection,
            strtr(
                <<<'SQL'
                    DELETE FROM {asset_task}
                    WHERE {asset_task_asset_id} IN (
                            SELECT {asset_id} FROM {assets} WHERE {asset_account_id} = :assetAccountId
                        )
                       OR {asset_task_task_id} IN (
                            SELECT {task_id} FROM {tasks} WHERE {task_account_id} = :taskAccountId
                        )
                    SQL,
                [
                    '{asset_task}' => AssetEntity::JOIN_TABLE_TASK,
                    '{asset_task_asset_id}' => AssetEntity::JOIN_COLUMN_ASSET_ID,
                    '{asset_task_task_id}' => AssetEntity::JOIN_COLUMN_TASK_ID,
                    '{asset_id}' => AssetEntity::COLUMN_ID,
                    '{asset_account_id}' => AssetEntity::COLUMN_ACCOUNT_ID,
                    '{assets}' => AssetEntity::TABLE,
                    '{task_id}' => TaskEntity::COLUMN_ID,
                    '{task_account_id}' => TaskEntity::COLUMN_ACCOUNT_ID,
                    '{tasks}' => TaskEntity::TABLE,
                ],
            ),
            ['assetAccountId' => $params['accountId'], 'taskAccountId' => $params['accountId']],
            ['assetAccountId' => $types['accountId'], 'taskAccountId' => $types['accountId']],
        );

        $purged += $this->executeStatement(
            $connection,
            strtr(
                <<<'SQL'
                    DELETE FROM {task_group_task}
                    WHERE {task_group_task_group_id} IN (
                            SELECT {task_group_id} FROM {task_groups} WHERE {task_group_account_id} = :groupAccountId
                        )
                       OR {task_group_task_task_id} IN (
                            SELECT {task_id} FROM {tasks} WHERE {task_account_id} = :taskAccountId
                        )
                    SQL,
                [
                    '{task_group_task}' => TaskGroupEntity::JOIN_TABLE_TASK,
                    '{task_group_task_group_id}' => TaskGroupEntity::JOIN_COLUMN_TASK_GROUP_ID,
                    '{task_group_task_task_id}' => TaskGroupEntity::JOIN_COLUMN_TASK_ID,
                    '{task_group_id}' => TaskGroupEntity::COLUMN_ID,
                    '{task_group_account_id}' => TaskGroupEntity::COLUMN_ACCOUNT_ID,
                    '{task_groups}' => TaskGroupEntity::TABLE,
                    '{task_id}' => TaskEntity::COLUMN_ID,
                    '{task_account_id}' => TaskEntity::COLUMN_ACCOUNT_ID,
                    '{tasks}' => TaskEntity::TABLE,
                ],
            ),
            ['groupAccountId' => $params['accountId'], 'taskAccountId' => $params['accountId']],
            ['groupAccountId' => $types['accountId'], 'taskAccountId' => $types['accountId']],
        );

        $purged += $this->executeStatement(
            $connection,
            strtr(
                'DELETE FROM {table} WHERE {account_id} = :accountId',
                [
                    '{table}' => TaskEntity::TABLE,
                    '{account_id}' => TaskEntity::COLUMN_ACCOUNT_ID,
                ],
            ),
            $params,
            $types,
        );

        $purged += $this->executeStatement(
            $connection,
            strtr(
                'DELETE FROM {table} WHERE {account_id} = :accountId',
                [
                    '{table}' => TaskGroupEntity::TABLE,
                    '{account_id}' => TaskGroupEntity::COLUMN_ACCOUNT_ID,
                ],
            ),
            $params,
            $types,
        );

        $purged += $this->executeStatement(
            $connection,
            strtr(
                'DELETE FROM {table} WHERE {account_id} = :accountId',
                [
                    '{table}' => AssetEntity::TABLE,
                    '{account_id}' => AssetEntity::COLUMN_ACCOUNT_ID,
                ],
            ),
            $params,
            $types,
        );

        $uploadRows = $connection->fetchAllAssociative(
            strtr(
                'DELETE FROM {table} WHERE {account_id} = :accountId RETURNING {id}, {status}, {staging_key}',
                [
                    '{table}' => FileUploadEntity::TABLE,
                    '{account_id}' => FileUploadEntity::COLUMN_ACCOUNT_ID,
                    '{id}' => FileUploadEntity::COLUMN_ID,
                    '{status}' => FileUploadEntity::COLUMN_STATUS,
                    '{staging_key}' => FileUploadEntity::COLUMN_STAGING_KEY,
                ],
            ),
            $params,
            $types,
        );
        $purged += count($uploadRows);
        $storageKeys = [...$storageKeys, ...$this->uploadStorageKeys($uploadRows, $platform)];
        $candidateFileIds = [
            ...$candidateFileIds,
            ...$this->completedUploadIds($uploadRows, $platform),
        ];

        $fileKeys = $this->purgeUnreferencedFiles($connection, $platform, $candidateFileIds);
        $purged += count($fileKeys);
        $storageKeys = [...$storageKeys, ...$fileKeys];

        $purged += $this->executeStatement(
            $connection,
            strtr(
                'DELETE FROM {table} WHERE {account_id} = :accountId',
                [
                    '{table}' => UserNotificationPreferencesEntity::TABLE,
                    '{account_id}' => UserNotificationPreferencesEntity::COLUMN_ACCOUNT_ID,
                ],
            ),
            $params,
            $types,
        );

        $purged += $this->executeStatement(
            $connection,
            strtr(
                'DELETE FROM {table} WHERE {account_id} = :accountId',
                [
                    '{table}' => AccountUserEntity::TABLE,
                    '{account_id}' => AccountUserEntity::COLUMN_ACCOUNT_ID,
                ],
            ),
            $params,
            $types,
        );

        $purged += $this->executeStatement(
            $connection,
            strtr(
                'DELETE FROM {table} WHERE {account_id} = :accountId',
                [
                    '{table}' => RefreshTokenEntity::TABLE,
                    '{account_id}' => RefreshTokenEntity::COLUMN_ACCOUNT_ID,
                ],
            ),
            $params,
            $types,
        );

        $purged += $this->executeStatement(
            $connection,
            strtr(
                'DELETE FROM {table} WHERE {id} = :accountId',
                [
                    '{table}' => AccountEntity::TABLE,
                    '{id}' => AccountEntity::COLUMN_ID,
                ],
            ),
            $params,
            $types,
        );

        return new RetentionPurgeResultModel($purged, $storageKeys);
    }

    public function listExpiredFileIds(string $cursor, int $limit, DateTimeImmutable $deletedBefore): array
    {
        return $this->listExpiredIds(
            FileEntity::TABLE,
            FileEntity::COLUMN_ID,
            FileEntity::COLUMN_DELETED_AT,
            $cursor,
            $limit,
            $deletedBefore,
        );
    }

    public function purgeFiles(array $fileIds): RetentionPurgeResultModel
    {
        $fileIds = ArrayUtils::uniquePreservingOrder($fileIds);
        if ($fileIds === []) {
            return new RetentionPurgeResultModel(0, []);
        }

        $connection = $this->entityManager->getConnection();
        $platform = $connection->getDatabasePlatform();
        [$placeholders, $params, $types] = DoctrineUuidUtils::expandInList($fileIds, $platform, 'fileId');

        $deletedKeys = $connection->fetchFirstColumn(
            strtr(
                'DELETE FROM {table} WHERE {id} IN ({placeholders}) RETURNING {storage_key}',
                [
                    '{table}' => FileEntity::TABLE,
                    '{id}' => FileEntity::COLUMN_ID,
                    '{placeholders}' => implode(', ', $placeholders),
                    '{storage_key}' => FileEntity::COLUMN_STORAGE_KEY,
                ],
            ),
            $params,
            $types,
        );

        $storageKeys = $this->stringKeys($deletedKeys);

        return new RetentionPurgeResultModel(count($storageKeys), $storageKeys);
    }

    public function listExpiredTaskIds(string $cursor, int $limit, DateTimeImmutable $deletedBefore): array
    {
        return $this->listExpiredIds(
            TaskEntity::TABLE,
            TaskEntity::COLUMN_ID,
            TaskEntity::COLUMN_DELETED_AT,
            $cursor,
            $limit,
            $deletedBefore,
        );
    }

    public function purgeTasks(array $taskIds): RetentionPurgeResultModel
    {
        $taskIds = ArrayUtils::uniquePreservingOrder($taskIds);
        if ($taskIds === []) {
            return new RetentionPurgeResultModel(0);
        }

        $connection = $this->entityManager->getConnection();
        $platform = $connection->getDatabasePlatform();
        [$placeholders, $params, $types] = DoctrineUuidUtils::expandInList($taskIds, $platform, 'taskId');
        $in = implode(', ', $placeholders);

        $purged = 0;
        $purged += $this->executeStatement(
            $connection,
            strtr(
                'DELETE FROM {table} WHERE {task_id} IN ({placeholders})',
                [
                    '{table}' => TaskUserEntity::TABLE,
                    '{task_id}' => TaskUserEntity::COLUMN_TASK_ID,
                    '{placeholders}' => $in,
                ],
            ),
            $params,
            $types,
        );
        $purged += $this->executeStatement(
            $connection,
            strtr(
                'DELETE FROM {table} WHERE {task_id} IN ({placeholders})',
                [
                    '{table}' => TaskGroupEntity::JOIN_TABLE_TASK,
                    '{task_id}' => TaskGroupEntity::JOIN_COLUMN_TASK_ID,
                    '{placeholders}' => $in,
                ],
            ),
            $params,
            $types,
        );
        $purged += $this->executeStatement(
            $connection,
            strtr(
                'DELETE FROM {table} WHERE {task_id} IN ({placeholders})',
                [
                    '{table}' => AssetEntity::JOIN_TABLE_TASK,
                    '{task_id}' => AssetEntity::JOIN_COLUMN_TASK_ID,
                    '{placeholders}' => $in,
                ],
            ),
            $params,
            $types,
        );
        $purged += $this->executeStatement(
            $connection,
            strtr(
                'DELETE FROM {table} WHERE {id} IN ({placeholders})',
                [
                    '{table}' => TaskEntity::TABLE,
                    '{id}' => TaskEntity::COLUMN_ID,
                    '{placeholders}' => $in,
                ],
            ),
            $params,
            $types,
        );

        return new RetentionPurgeResultModel($purged);
    }

    public function listExpiredTaskGroupIds(string $cursor, int $limit, DateTimeImmutable $deletedBefore): array
    {
        return $this->listExpiredIds(
            TaskGroupEntity::TABLE,
            TaskGroupEntity::COLUMN_ID,
            TaskGroupEntity::COLUMN_DELETED_AT,
            $cursor,
            $limit,
            $deletedBefore,
        );
    }

    public function purgeTaskGroups(array $taskGroupIds): RetentionPurgeResultModel
    {
        $taskGroupIds = ArrayUtils::uniquePreservingOrder($taskGroupIds);
        if ($taskGroupIds === []) {
            return new RetentionPurgeResultModel(0);
        }

        $connection = $this->entityManager->getConnection();
        $platform = $connection->getDatabasePlatform();
        [$placeholders, $params, $types] = DoctrineUuidUtils::expandInList($taskGroupIds, $platform, 'taskGroupId');
        $in = implode(', ', $placeholders);

        $purged = 0;
        $purged += $this->executeStatement(
            $connection,
            strtr(
                'DELETE FROM {table} WHERE {group_id} IN ({placeholders})',
                [
                    '{table}' => TaskGroupEntity::JOIN_TABLE_TASK,
                    '{group_id}' => TaskGroupEntity::JOIN_COLUMN_TASK_GROUP_ID,
                    '{placeholders}' => $in,
                ],
            ),
            $params,
            $types,
        );
        $purged += $this->executeStatement(
            $connection,
            strtr(
                'DELETE FROM {table} WHERE {id} IN ({placeholders})',
                [
                    '{table}' => TaskGroupEntity::TABLE,
                    '{id}' => TaskGroupEntity::COLUMN_ID,
                    '{placeholders}' => $in,
                ],
            ),
            $params,
            $types,
        );

        return new RetentionPurgeResultModel($purged);
    }

    public function listExpiredAssetIds(string $cursor, int $limit, DateTimeImmutable $deletedBefore): array
    {
        return $this->listExpiredIds(
            AssetEntity::TABLE,
            AssetEntity::COLUMN_ID,
            AssetEntity::COLUMN_DELETED_AT,
            $cursor,
            $limit,
            $deletedBefore,
        );
    }

    public function purgeAssets(array $assetIds): RetentionPurgeResultModel
    {
        $assetIds = ArrayUtils::uniquePreservingOrder($assetIds);
        if ($assetIds === []) {
            return new RetentionPurgeResultModel(0);
        }

        $connection = $this->entityManager->getConnection();
        $platform = $connection->getDatabasePlatform();
        [$placeholders, $params, $types] = DoctrineUuidUtils::expandInList($assetIds, $platform, 'assetId');
        $in = implode(', ', $placeholders);

        $purged = 0;
        $purged += $this->executeStatement(
            $connection,
            strtr(
                'DELETE FROM {table} WHERE {asset_id} IN ({placeholders})',
                [
                    '{table}' => AssetFileEntity::TABLE,
                    '{asset_id}' => AssetFileEntity::COLUMN_ASSET_ID,
                    '{placeholders}' => $in,
                ],
            ),
            $params,
            $types,
        );
        $purged += $this->executeStatement(
            $connection,
            strtr(
                'DELETE FROM {table} WHERE {asset_id} IN ({placeholders})',
                [
                    '{table}' => AssetEntity::JOIN_TABLE_TASK,
                    '{asset_id}' => AssetEntity::JOIN_COLUMN_ASSET_ID,
                    '{placeholders}' => $in,
                ],
            ),
            $params,
            $types,
        );
        $purged += $this->executeStatement(
            $connection,
            strtr(
                'DELETE FROM {table} WHERE {id} IN ({placeholders})',
                [
                    '{table}' => AssetEntity::TABLE,
                    '{id}' => AssetEntity::COLUMN_ID,
                    '{placeholders}' => $in,
                ],
            ),
            $params,
            $types,
        );

        return new RetentionPurgeResultModel($purged);
    }

    public function listExpiredUserIds(string $cursor, int $limit, DateTimeImmutable $deletedBefore): array
    {
        return $this->listExpiredIds(
            UserEntity::TABLE,
            UserEntity::COLUMN_ID,
            UserEntity::COLUMN_DELETED_AT,
            $cursor,
            $limit,
            $deletedBefore,
        );
    }

    public function purgeUsers(array $userIds): RetentionPurgeResultModel
    {
        $userIds = ArrayUtils::uniquePreservingOrder($userIds);
        if ($userIds === []) {
            return new RetentionPurgeResultModel(0);
        }

        $connection = $this->entityManager->getConnection();
        $platform = $connection->getDatabasePlatform();
        [$placeholders, $params, $types] = DoctrineUuidUtils::expandInList($userIds, $platform, 'userId');
        $in = implode(', ', $placeholders);
        $purged = 0;

        $uploadRows = $connection->fetchAllAssociative(
            strtr(
                'DELETE FROM {table} WHERE {owner_id} IN ({placeholders}) RETURNING {id}, {status}, {staging_key}',
                [
                    '{table}' => FileUploadEntity::TABLE,
                    '{owner_id}' => FileUploadEntity::COLUMN_OWNER_ID,
                    '{id}' => FileUploadEntity::COLUMN_ID,
                    '{status}' => FileUploadEntity::COLUMN_STATUS,
                    '{staging_key}' => FileUploadEntity::COLUMN_STAGING_KEY,
                    '{placeholders}' => $in,
                ],
            ),
            $params,
            $types,
        );
        $purged += count($uploadRows);
        $storageKeys = $this->uploadStorageKeys($uploadRows, $platform);
        $candidateFileIds = $this->completedUploadIds($uploadRows, $platform);

        $purged += $this->executeStatement(
            $connection,
            strtr(
                'DELETE FROM {table} WHERE {user_id} IN ({placeholders})',
                [
                    '{table}' => TaskUserEntity::TABLE,
                    '{user_id}' => TaskUserEntity::COLUMN_USER_ID,
                    '{placeholders}' => $in,
                ],
            ),
            $params,
            $types,
        );
        $purged += $this->executeStatement(
            $connection,
            strtr(
                'DELETE FROM {table} WHERE {user_id} IN ({placeholders})',
                [
                    '{table}' => UserNotificationPreferencesEntity::TABLE,
                    '{user_id}' => UserNotificationPreferencesEntity::COLUMN_USER_ID,
                    '{placeholders}' => $in,
                ],
            ),
            $params,
            $types,
        );
        $purged += $this->executeStatement(
            $connection,
            strtr(
                'DELETE FROM {table} WHERE {user_id} IN ({placeholders})',
                [
                    '{table}' => AccountUserEntity::TABLE,
                    '{user_id}' => AccountUserEntity::COLUMN_USER_ID,
                    '{placeholders}' => $in,
                ],
            ),
            $params,
            $types,
        );
        $purged += $this->executeStatement(
            $connection,
            strtr(
                'DELETE FROM {table} WHERE {user_id} IN ({placeholders})',
                [
                    '{table}' => RefreshTokenEntity::TABLE,
                    '{user_id}' => RefreshTokenEntity::COLUMN_USER_ID,
                    '{placeholders}' => $in,
                ],
            ),
            $params,
            $types,
        );
        $purged += $this->executeStatement(
            $connection,
            strtr(
                'DELETE FROM {table} WHERE {id} IN ({placeholders})',
                [
                    '{table}' => UserEntity::TABLE,
                    '{id}' => UserEntity::COLUMN_ID,
                    '{placeholders}' => $in,
                ],
            ),
            $params,
            $types,
        );

        $fileKeys = $this->purgeUnreferencedFiles($connection, $platform, $candidateFileIds);
        $purged += count($fileKeys);
        $storageKeys = [...$storageKeys, ...$fileKeys];

        return new RetentionPurgeResultModel($purged, $storageKeys);
    }

    /**
     * @param array<string, mixed>         $params
     * @param array<string, ParameterType> $types
     */
    private function executeStatement(Connection $connection, string $sql, array $params, array $types): int
    {
        return (int) $connection->executeStatement($sql, $params, $types);
    }

    /**
     * @param list<string> $fileIds
     *
     * @return list<string>
     */
    private function purgeUnreferencedFiles(Connection $connection, AbstractPlatform $platform, array $fileIds): array
    {
        $fileIds = ArrayUtils::uniquePreservingOrder($fileIds);
        if ($fileIds === []) {
            return [];
        }

        [$placeholders, $params, $types] = DoctrineUuidUtils::expandInList($fileIds, $platform, 'purgeFileId');
        $storageKeys = $connection->fetchFirstColumn(
            strtr(
                <<<'SQL'
                    DELETE FROM {files} f
                    WHERE f.{file_id} IN ({placeholders})
                      AND NOT EXISTS (SELECT 1 FROM {asset_file} af WHERE af.{asset_file_file_id} = f.{file_id})
                      AND NOT EXISTS (SELECT 1 FROM {users} u WHERE u.{avatar_file_id} = f.{file_id})
                    RETURNING f.{storage_key}
                    SQL,
                [
                    '{files}' => FileEntity::TABLE,
                    '{file_id}' => FileEntity::COLUMN_ID,
                    '{asset_file}' => AssetFileEntity::TABLE,
                    '{asset_file_file_id}' => AssetFileEntity::COLUMN_FILE_ID,
                    '{users}' => UserEntity::TABLE,
                    '{avatar_file_id}' => UserEntity::COLUMN_AVATAR_FILE_ID,
                    '{storage_key}' => FileEntity::COLUMN_STORAGE_KEY,
                    '{placeholders}' => implode(', ', $placeholders),
                ],
            ),
            $params,
            $types,
        );

        return $this->stringKeys($storageKeys);
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return list<string>
     */
    private function completedUploadIds(array $rows, AbstractPlatform $platform): array
    {
        $ids = [];

        foreach ($rows as $row) {
            if (($row[FileUploadEntity::COLUMN_STATUS] ?? null) !== FileUploadStatusEnum::Completed->value) {
                continue;
            }

            $ids[] = DoctrineUuidUtils::binaryToString(
                $row[FileUploadEntity::COLUMN_ID] ?? null,
                $platform,
            );
        }

        return $ids;
    }

    /**
     * @return list<string>
     */
    private function listExpiredIds(
        string $table,
        string $idColumn,
        string $deletedAtColumn,
        string $cursor,
        int $limit,
        DateTimeImmutable $deletedBefore,
    ): array {
        $connection = $this->entityManager->getConnection();
        $platform = $connection->getDatabasePlatform();

        $sql = strtr(
            <<<'SQL'
                SELECT {id}
                FROM {table}
                WHERE {deleted_at} IS NOT NULL
                  AND {deleted_at} <= :deletedBefore
                  AND {id} > :cursor
                ORDER BY {id} ASC
                LIMIT :limit
                SQL,
            [
                '{id}' => $idColumn,
                '{table}' => $table,
                '{deleted_at}' => $deletedAtColumn,
            ],
        );

        $ids = $connection->fetchFirstColumn(
            $sql,
            [
                'deletedBefore' => $deletedBefore,
                'cursor' => DoctrineUuidUtils::toDatabaseValue($cursor, $platform),
                'limit' => $limit,
            ],
            [
                'deletedBefore' => Types::DATETIME_IMMUTABLE,
                'cursor' => DoctrineUuidUtils::bindingType(),
                'limit' => ParameterType::INTEGER,
            ],
        );

        return DoctrineUuidUtils::binaryToStringArray($ids, $platform);
    }

    /**
     * @param list<mixed> $keys
     *
     * @return list<string>
     */
    private function stringKeys(array $keys): array
    {
        $storageKeys = [];

        foreach ($keys as $key) {
            if (!is_string($key)) {
                throw new LogicException('Expected storage key string from the files table.');
            }

            $storageKeys[] = $key;
        }

        return $storageKeys;
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return list<string>
     */
    private function uploadStorageKeys(array $rows, AbstractPlatform $platform): array
    {
        $storageKeys = [];

        foreach ($rows as $row) {
            $status = $row[FileUploadEntity::COLUMN_STATUS] ?? null;
            $stagingKey = $row[FileUploadEntity::COLUMN_STAGING_KEY] ?? null;

            if (!is_string($status) || !is_string($stagingKey)) {
                throw new LogicException('Expected status and staging key strings from file_uploads.');
            }

            if ($status === FileUploadStatusEnum::Completed->value) {
                continue;
            }

            $id = DoctrineUuidUtils::binaryToString(
                $row[FileUploadEntity::COLUMN_ID] ?? null,
                $platform,
            );

            $storageKeys[] = $stagingKey;
            $storageKeys[] = FileModel::storageKey($id);
        }

        return $storageKeys;
    }
}
