<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Repository;

use App\Application\Port\Integrity\OrphanCleanupRepositoryInterface;
use App\Infrastructure\Persistence\Doctrine\Entity\AssetEntity;
use App\Infrastructure\Persistence\Doctrine\Entity\FileEntity;
use App\Infrastructure\Persistence\Doctrine\Entity\FileUploadEntity;
use App\Infrastructure\Persistence\Doctrine\Entity\TaskEntity;
use App\Infrastructure\Persistence\Doctrine\Entity\TaskGroupEntity;
use App\Infrastructure\Persistence\Doctrine\Entity\TaskUserEntity;
use App\Infrastructure\Persistence\Doctrine\Entity\UserEntity;
use App\Infrastructure\Persistence\Doctrine\Entity\UserNotificationPreferencesEntity;
use App\Infrastructure\Persistence\Doctrine\Utils\DoctrineUuidUtils;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Read-only cross-entity lookup of owner ids absent from the users table.
 * Repairs live in the owning domain use cases.
 */
final readonly class DoctrineOrphanCleanupRepository implements OrphanCleanupRepositoryInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function listMissingOwnerIdsBatch(string $cursor, int $limit): array
    {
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
                    UNION
                    SELECT fu.{file_upload_owner_id} AS owner_id
                    FROM {file_uploads} fu
                    WHERE NOT EXISTS (SELECT 1 FROM {users} u WHERE u.{user_id} = fu.{file_upload_owner_id})
                    UNION
                    SELECT p.{preference_user_id} AS owner_id
                    FROM {preferences} p
                    WHERE NOT EXISTS (SELECT 1 FROM {users} u WHERE u.{user_id} = p.{preference_user_id})
                    UNION
                    SELECT tu.{task_users_user_id} AS owner_id
                    FROM {task_users} tu
                    WHERE NOT EXISTS (SELECT 1 FROM {users} u WHERE u.{user_id} = tu.{task_users_user_id})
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
                '{file_upload_owner_id}' => FileUploadEntity::COLUMN_OWNER_ID,
                '{preference_user_id}' => UserNotificationPreferencesEntity::COLUMN_USER_ID,
                '{task_users_user_id}' => TaskUserEntity::COLUMN_USER_ID,
                '{user_id}' => UserEntity::COLUMN_ID,
                '{tasks}' => TaskEntity::TABLE,
                '{assets}' => AssetEntity::TABLE,
                '{files}' => FileEntity::TABLE,
                '{task_groups}' => TaskGroupEntity::TABLE,
                '{file_uploads}' => FileUploadEntity::TABLE,
                '{preferences}' => UserNotificationPreferencesEntity::TABLE,
                '{task_users}' => TaskUserEntity::TABLE,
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
}
