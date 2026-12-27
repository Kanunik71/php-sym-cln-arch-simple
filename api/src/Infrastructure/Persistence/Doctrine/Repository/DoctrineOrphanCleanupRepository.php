<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Repository;

use App\Application\Port\Integrity\OrphanCleanupRepositoryInterface;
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
use App\Infrastructure\Persistence\Doctrine\Mapper\FileUploadCleanupItemMapper;
use App\Infrastructure\Persistence\Doctrine\Utils\DoctrineUuidUtils;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;

/**
 * Raw batched repairs of rows whose referenced parent row is missing.
 * Runs in the orphan reconciliation job only; explicit deletes live in the
 * domain use cases/repositories.
 */
final readonly class DoctrineOrphanCleanupRepository implements OrphanCleanupRepositoryInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private FileUploadCleanupItemMapper $fileUploadCleanupItemMapper,
    ) {
    }

    public function listMissingOwnerIdsBatch(string $cursor, int $limit): array
    {
        $this->assertLimit($limit);

        $connection = $this->entityManager->getConnection();
        $platform = $connection->getDatabasePlatform();

        $sql = strtr(
            <<<'SQL'
                SELECT o.owner_id
                FROM (
                    SELECT t.{task_owner_id} AS owner_id
                    FROM {tasks} t
                    WHERE NOT EXISTS (SELECT 1 FROM {users} u WHERE u.{user_id} = t.{task_owner_id})
                    UNION
                    SELECT a.{asset_owner_id} AS owner_id
                    FROM {assets} a
                    WHERE NOT EXISTS (SELECT 1 FROM {users} u WHERE u.{user_id} = a.{asset_owner_id})
                    UNION
                    SELECT f.{file_owner_id} AS owner_id
                    FROM {files} f
                    WHERE NOT EXISTS (SELECT 1 FROM {users} u WHERE u.{user_id} = f.{file_owner_id})
                    UNION
                    SELECT g.{task_group_owner_id} AS owner_id
                    FROM {task_groups} g
                    WHERE NOT EXISTS (SELECT 1 FROM {users} u WHERE u.{user_id} = g.{task_group_owner_id})
                ) o
                WHERE o.owner_id > :cursor
                ORDER BY o.owner_id ASC
                LIMIT :limit
                SQL,
            [
                '{task_owner_id}' => TaskEntity::COLUMN_OWNER_ID,
                '{asset_owner_id}' => AssetEntity::COLUMN_OWNER_ID,
                '{file_owner_id}' => FileEntity::COLUMN_OWNER_ID,
                '{task_group_owner_id}' => TaskGroupEntity::COLUMN_OWNER_ID,
                '{user_id}' => UserEntity::COLUMN_ID,
                '{tasks}' => TaskEntity::TABLE,
                '{assets}' => AssetEntity::TABLE,
                '{files}' => FileEntity::TABLE,
                '{task_groups}' => TaskGroupEntity::TABLE,
                '{users}' => UserEntity::TABLE,
            ],
        );

        $ids = $connection->fetchFirstColumn(
            $sql,
            [
                'cursor' => DoctrineUuidUtils::toDatabaseValue($cursor, $platform),
                'limit' => $limit,
            ],
            [
                'cursor' => DoctrineUuidUtils::bindingType(),
                'limit' => ParameterType::INTEGER,
            ],
        );

        return DoctrineUuidUtils::binaryToStringArray($ids, $platform);
    }

    public function deleteOrphanedAssetTaskBatch(int $limit): int
    {
        $this->assertLimit($limit);

        $connection = $this->entityManager->getConnection();

        $sql = strtr(
            <<<'SQL'
                WITH batch AS (
                    SELECT at.{asset_task_asset_id}, at.{asset_task_task_id}
                    FROM {asset_task} at
                    WHERE NOT EXISTS (SELECT 1 FROM {assets} a WHERE a.{asset_id} = at.{asset_task_asset_id})
                       OR NOT EXISTS (SELECT 1 FROM {tasks} t WHERE t.{task_id} = at.{asset_task_task_id})
                    ORDER BY at.{asset_task_asset_id}, at.{asset_task_task_id}
                    LIMIT :limit
                    FOR UPDATE SKIP LOCKED
                )
                DELETE FROM {asset_task} at
                USING batch b
                WHERE at.{asset_task_asset_id} = b.{asset_task_asset_id}
                  AND at.{asset_task_task_id} = b.{asset_task_task_id}
                SQL,
            [
                '{asset_task}' => AssetEntity::JOIN_TABLE_TASK,
                '{asset_task_asset_id}' => AssetEntity::JOIN_COLUMN_ASSET_ID,
                '{asset_task_task_id}' => AssetEntity::JOIN_COLUMN_TASK_ID,
                '{assets}' => AssetEntity::TABLE,
                '{asset_id}' => AssetEntity::COLUMN_ID,
                '{tasks}' => TaskEntity::TABLE,
                '{task_id}' => TaskEntity::COLUMN_ID,
            ],
        );

        return (int) $connection->executeStatement($sql, ['limit' => $limit], ['limit' => ParameterType::INTEGER]);
    }

    public function deleteOrphanedTaskUsersBatch(int $limit): int
    {
        $this->assertLimit($limit);

        $connection = $this->entityManager->getConnection();

        $sql = strtr(
            <<<'SQL'
                WITH batch AS (
                    SELECT tu.{task_users_id}
                    FROM {task_users} tu
                    WHERE NOT EXISTS (SELECT 1 FROM {tasks} t WHERE t.{task_id} = tu.{task_users_task_id})
                       OR NOT EXISTS (SELECT 1 FROM {users} u WHERE u.{user_id} = tu.{task_users_user_id})
                    ORDER BY tu.{task_users_id}
                    LIMIT :limit
                    FOR UPDATE SKIP LOCKED
                )
                DELETE FROM {task_users} tu
                USING batch b
                WHERE tu.{task_users_id} = b.{task_users_id}
                SQL,
            [
                '{task_users}' => TaskUserEntity::TABLE,
                '{task_users_id}' => TaskUserEntity::COLUMN_ID,
                '{task_users_task_id}' => TaskUserEntity::COLUMN_TASK_ID,
                '{task_users_user_id}' => TaskUserEntity::COLUMN_USER_ID,
                '{tasks}' => TaskEntity::TABLE,
                '{task_id}' => TaskEntity::COLUMN_ID,
                '{users}' => UserEntity::TABLE,
                '{user_id}' => UserEntity::COLUMN_ID,
            ],
        );

        return (int) $connection->executeStatement($sql, ['limit' => $limit], ['limit' => ParameterType::INTEGER]);
    }

    public function deleteOrphanedAssetFilesBatch(int $limit): array
    {
        $this->assertLimit($limit);

        $connection = $this->entityManager->getConnection();
        $platform = $connection->getDatabasePlatform();

        $sql = strtr(
            <<<'SQL'
                WITH batch AS (
                    SELECT af.{asset_file_asset_id}, af.{asset_file_file_id}
                    FROM {asset_file} af
                    WHERE NOT EXISTS (SELECT 1 FROM {assets} a WHERE a.{asset_id} = af.{asset_file_asset_id})
                       OR NOT EXISTS (SELECT 1 FROM {files} f WHERE f.{file_id} = af.{asset_file_file_id})
                    ORDER BY af.{asset_file_asset_id}, af.{asset_file_file_id}
                    LIMIT :limit
                    FOR UPDATE SKIP LOCKED
                )
                DELETE FROM {asset_file} af
                USING batch b
                WHERE af.{asset_file_asset_id} = b.{asset_file_asset_id}
                  AND af.{asset_file_file_id} = b.{asset_file_file_id}
                RETURNING af.{asset_file_file_id}
                SQL,
            [
                '{asset_file}' => AssetFileEntity::TABLE,
                '{asset_file_asset_id}' => AssetFileEntity::COLUMN_ASSET_ID,
                '{asset_file_file_id}' => AssetFileEntity::COLUMN_FILE_ID,
                '{assets}' => AssetEntity::TABLE,
                '{asset_id}' => AssetEntity::COLUMN_ID,
                '{files}' => FileEntity::TABLE,
                '{file_id}' => FileEntity::COLUMN_ID,
            ],
        );

        $binaryIds = $connection->fetchFirstColumn($sql, ['limit' => $limit], ['limit' => ParameterType::INTEGER]);

        return DoctrineUuidUtils::binaryToStringArray($binaryIds, $platform);
    }

    public function deleteOrphanedTaskGroupTasksBatch(int $limit): array
    {
        $this->assertLimit($limit);

        $connection = $this->entityManager->getConnection();
        $platform = $connection->getDatabasePlatform();

        $sql = strtr(
            <<<'SQL'
                WITH batch AS (
                    SELECT tgt.{task_group_task_group_id}, tgt.{task_group_task_task_id}
                    FROM {task_group_task} tgt
                    WHERE NOT EXISTS (SELECT 1 FROM {task_groups} g WHERE g.{task_group_id} = tgt.{task_group_task_group_id})
                       OR NOT EXISTS (SELECT 1 FROM {tasks} t WHERE t.{task_id} = tgt.{task_group_task_task_id})
                    ORDER BY tgt.{task_group_task_group_id}, tgt.{task_group_task_task_id}
                    LIMIT :limit
                    FOR UPDATE SKIP LOCKED
                )
                DELETE FROM {task_group_task} tgt
                USING batch b
                WHERE tgt.{task_group_task_group_id} = b.{task_group_task_group_id}
                  AND tgt.{task_group_task_task_id} = b.{task_group_task_task_id}
                RETURNING tgt.{task_group_task_group_id}
                SQL,
            [
                '{task_group_task}' => TaskGroupEntity::JOIN_TABLE_TASK,
                '{task_group_task_group_id}' => TaskGroupEntity::JOIN_COLUMN_TASK_GROUP_ID,
                '{task_group_task_task_id}' => TaskGroupEntity::JOIN_COLUMN_TASK_ID,
                '{task_groups}' => TaskGroupEntity::TABLE,
                '{task_group_id}' => TaskGroupEntity::COLUMN_ID,
                '{tasks}' => TaskEntity::TABLE,
                '{task_id}' => TaskEntity::COLUMN_ID,
            ],
        );

        $binaryIds = $connection->fetchFirstColumn($sql, ['limit' => $limit], ['limit' => ParameterType::INTEGER]);

        return DoctrineUuidUtils::binaryToStringArray($binaryIds, $platform);
    }

    public function clearOrphanedTaskParentsBatch(int $limit): int
    {
        $this->assertLimit($limit);

        $connection = $this->entityManager->getConnection();

        $sql = strtr(
            <<<'SQL'
                WITH batch AS (
                    SELECT t.{task_id}
                    FROM {tasks} t
                    WHERE t.{task_parent_id} IS NOT NULL
                      AND NOT EXISTS (SELECT 1 FROM {tasks} p WHERE p.{parent_task_id} = t.{task_parent_id})
                    ORDER BY t.{task_id}
                    LIMIT :limit
                    FOR UPDATE SKIP LOCKED
                )
                UPDATE {tasks} t
                SET {task_parent_id} = NULL
                FROM batch b
                WHERE t.{task_id} = b.{task_id}
                SQL,
            [
                '{tasks}' => TaskEntity::TABLE,
                '{task_id}' => TaskEntity::COLUMN_ID,
                '{task_parent_id}' => TaskEntity::COLUMN_PARENT_ID,
                '{parent_task_id}' => TaskEntity::COLUMN_ID,
            ],
        );

        return (int) $connection->executeStatement($sql, ['limit' => $limit], ['limit' => ParameterType::INTEGER]);
    }

    public function clearOrphanedUserAvatarsBatch(int $limit): int
    {
        $this->assertLimit($limit);

        $connection = $this->entityManager->getConnection();

        $sql = strtr(
            <<<'SQL'
                WITH batch AS (
                    SELECT u.{user_id}
                    FROM {users} u
                    WHERE u.{avatar_file_id} IS NOT NULL
                      AND NOT EXISTS (SELECT 1 FROM {files} f WHERE f.{file_id} = u.{avatar_file_id})
                    ORDER BY u.{user_id}
                    LIMIT :limit
                    FOR UPDATE SKIP LOCKED
                )
                UPDATE {users} u
                SET {avatar_file_id} = NULL
                FROM batch b
                WHERE u.{user_id} = b.{user_id}
                SQL,
            [
                '{users}' => UserEntity::TABLE,
                '{files}' => FileEntity::TABLE,
                '{user_id}' => UserEntity::COLUMN_ID,
                '{avatar_file_id}' => UserEntity::COLUMN_AVATAR_FILE_ID,
                '{file_id}' => FileEntity::COLUMN_ID,
            ],
        );

        return (int) $connection->executeStatement($sql, ['limit' => $limit], ['limit' => ParameterType::INTEGER]);
    }

    public function deleteOrphanedRefreshTokensBatch(int $limit): int
    {
        $this->assertLimit($limit);

        $connection = $this->entityManager->getConnection();

        $sql = strtr(
            <<<'SQL'
                WITH batch AS (
                    SELECT rt.{refresh_token_id}
                    FROM {refresh_tokens} rt
                    WHERE NOT EXISTS (SELECT 1 FROM {users} u WHERE u.{user_id} = rt.{refresh_token_user_id})
                    ORDER BY rt.{refresh_token_id}
                    LIMIT :limit
                    FOR UPDATE SKIP LOCKED
                )
                DELETE FROM {refresh_tokens} rt
                USING batch b
                WHERE rt.{refresh_token_id} = b.{refresh_token_id}
                SQL,
            [
                '{refresh_tokens}' => RefreshTokenEntity::TABLE,
                '{refresh_token_id}' => RefreshTokenEntity::COLUMN_ID,
                '{refresh_token_user_id}' => RefreshTokenEntity::COLUMN_USER_ID,
                '{users}' => UserEntity::TABLE,
                '{user_id}' => UserEntity::COLUMN_ID,
            ],
        );

        return (int) $connection->executeStatement($sql, ['limit' => $limit], ['limit' => ParameterType::INTEGER]);
    }

    public function deleteOrphanedNotificationPreferencesBatch(int $limit): int
    {
        $this->assertLimit($limit);

        $connection = $this->entityManager->getConnection();

        $sql = strtr(
            <<<'SQL'
                WITH batch AS (
                    SELECT p.{preference_id}
                    FROM {preferences} p
                    WHERE NOT EXISTS (SELECT 1 FROM {users} u WHERE u.{user_id} = p.{preference_user_id})
                    ORDER BY p.{preference_id}
                    LIMIT :limit
                    FOR UPDATE SKIP LOCKED
                )
                DELETE FROM {preferences} p
                USING batch b
                WHERE p.{preference_id} = b.{preference_id}
                SQL,
            [
                '{preferences}' => UserNotificationPreferencesEntity::TABLE,
                '{preference_id}' => UserNotificationPreferencesEntity::COLUMN_ID,
                '{preference_user_id}' => UserNotificationPreferencesEntity::COLUMN_USER_ID,
                '{users}' => UserEntity::TABLE,
                '{user_id}' => UserEntity::COLUMN_ID,
            ],
        );

        return (int) $connection->executeStatement($sql, ['limit' => $limit], ['limit' => ParameterType::INTEGER]);
    }

    public function deleteOrphanedFileUploadsBatch(int $limit): array
    {
        $this->assertLimit($limit);

        $connection = $this->entityManager->getConnection();
        $platform = $connection->getDatabasePlatform();

        $sql = strtr(
            <<<'SQL'
                WITH batch AS (
                    SELECT fu.{file_upload_id}
                    FROM {file_uploads} fu
                    WHERE NOT EXISTS (SELECT 1 FROM {users} u WHERE u.{user_id} = fu.{file_upload_owner_id})
                    ORDER BY fu.{file_upload_expires_at}, fu.{file_upload_id}
                    LIMIT :limit
                    FOR UPDATE SKIP LOCKED
                )
                DELETE FROM {file_uploads} fu
                USING batch b
                WHERE fu.{file_upload_id} = b.{file_upload_id}
                RETURNING fu.{file_upload_id}, fu.{file_upload_status}, fu.{file_upload_staging_key}
                SQL,
            [
                '{file_uploads}' => FileUploadEntity::TABLE,
                '{file_upload_id}' => FileUploadEntity::COLUMN_ID,
                '{file_upload_owner_id}' => FileUploadEntity::COLUMN_OWNER_ID,
                '{file_upload_expires_at}' => FileUploadEntity::COLUMN_EXPIRES_AT,
                '{file_upload_status}' => FileUploadEntity::COLUMN_STATUS,
                '{file_upload_staging_key}' => FileUploadEntity::COLUMN_STAGING_KEY,
                '{users}' => UserEntity::TABLE,
                '{user_id}' => UserEntity::COLUMN_ID,
            ],
        );

        /** @var list<array<string, mixed>> $rows */
        $rows = $connection->fetchAllAssociative($sql, ['limit' => $limit], ['limit' => ParameterType::INTEGER]);

        return $this->fileUploadCleanupItemMapper->toModels($rows, $platform);
    }

    private function assertLimit(int $limit): void
    {
        if ($limit < 1) {
            throw new LogicException('Batch limit must be at least 1.');
        }
    }
}
