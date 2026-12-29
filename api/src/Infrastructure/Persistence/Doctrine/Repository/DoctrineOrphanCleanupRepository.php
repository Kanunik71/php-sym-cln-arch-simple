<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Repository;

use App\Application\Enum\File\FileUploadStatusEnum;
use App\Application\Port\Integrity\OrphanCleanupRepositoryInterface;
use App\Infrastructure\Persistence\Doctrine\Entity\AccountEntity;
use App\Infrastructure\Persistence\Doctrine\Entity\AccountUserEntity;
use App\Infrastructure\Persistence\Doctrine\Entity\FileUploadEntity;
use App\Infrastructure\Persistence\Doctrine\Entity\TaskUserEntity;
use App\Infrastructure\Persistence\Doctrine\Entity\UserEntity;
use App\Infrastructure\Persistence\Doctrine\Entity\UserNotificationPreferencesEntity;
use App\Infrastructure\Persistence\Doctrine\Utils\DoctrineUuidUtils;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Read-only cross-entity lookup of parent ids referenced by technical rows
 * but absent from their parent tables. Repairs live in the owning use cases.
 */
final readonly class DoctrineOrphanCleanupRepository implements OrphanCleanupRepositoryInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function listMissingUserIdsBatch(string $cursor, int $limit): array
    {
        $connection = $this->entityManager->getConnection();
        $platform = $connection->getDatabasePlatform();

        $sql = strtr(
            <<<'SQL'
                SELECT o.id
                FROM (
                    SELECT tu.{task_users_user_id} AS id
                    FROM {task_users} tu
                    WHERE NOT EXISTS (SELECT 1 FROM {users} u WHERE u.{user_id} = tu.{task_users_user_id})
                    UNION
                    SELECT fu.{file_upload_owner_id} AS id
                    FROM {file_uploads} fu
                    WHERE fu.{file_upload_status} <> :completed
                      AND NOT EXISTS (SELECT 1 FROM {users} u WHERE u.{user_id} = fu.{file_upload_owner_id})
                    UNION
                    SELECT p.{preference_user_id} AS id
                    FROM {preferences} p
                    WHERE NOT EXISTS (SELECT 1 FROM {users} u WHERE u.{user_id} = p.{preference_user_id})
                    UNION
                    SELECT au.{account_user_user_id} AS id
                    FROM {account_users} au
                    WHERE NOT EXISTS (SELECT 1 FROM {users} u WHERE u.{user_id} = au.{account_user_user_id})
                ) o
                WHERE o.id > :cursor
                ORDER BY o.id ASC
                LIMIT :limit
                SQL,
            [
                '{task_users_user_id}' => TaskUserEntity::COLUMN_USER_ID,
                '{file_upload_owner_id}' => FileUploadEntity::COLUMN_OWNER_ID,
                '{file_upload_status}' => FileUploadEntity::COLUMN_STATUS,
                '{preference_user_id}' => UserNotificationPreferencesEntity::COLUMN_USER_ID,
                '{account_user_user_id}' => AccountUserEntity::COLUMN_USER_ID,
                '{user_id}' => UserEntity::COLUMN_ID,
                '{task_users}' => TaskUserEntity::TABLE,
                '{file_uploads}' => FileUploadEntity::TABLE,
                '{preferences}' => UserNotificationPreferencesEntity::TABLE,
                '{account_users}' => AccountUserEntity::TABLE,
                '{users}' => UserEntity::TABLE,
            ],
        );

        $ids = $connection->fetchFirstColumn(
            $sql,
            [
                'completed' => FileUploadStatusEnum::Completed->value,
                'cursor' => DoctrineUuidUtils::toDatabaseValue($cursor, $platform),
                'limit' => $limit,
            ],
            [
                'completed' => ParameterType::STRING,
                'cursor' => DoctrineUuidUtils::bindingType(),
                'limit' => ParameterType::INTEGER,
            ],
        );

        return DoctrineUuidUtils::binaryToStringArray($ids, $platform);
    }

    public function listMissingAccountIdsBatch(string $cursor, int $limit): array
    {
        $connection = $this->entityManager->getConnection();
        $platform = $connection->getDatabasePlatform();

        $sql = strtr(
            <<<'SQL'
                SELECT o.id
                FROM (
                    SELECT fu.{file_upload_account_id} AS id
                    FROM {file_uploads} fu
                    WHERE fu.{file_upload_status} <> :completed
                      AND NOT EXISTS (SELECT 1 FROM {accounts} a WHERE a.{account_id} = fu.{file_upload_account_id})
                    UNION
                    SELECT p.{preference_account_id} AS id
                    FROM {preferences} p
                    WHERE NOT EXISTS (SELECT 1 FROM {accounts} a WHERE a.{account_id} = p.{preference_account_id})
                    UNION
                    SELECT au.{account_user_account_id} AS id
                    FROM {account_users} au
                    WHERE NOT EXISTS (SELECT 1 FROM {accounts} a WHERE a.{account_id} = au.{account_user_account_id})
                ) o
                WHERE o.id > :cursor
                ORDER BY o.id ASC
                LIMIT :limit
                SQL,
            [
                '{file_upload_account_id}' => FileUploadEntity::COLUMN_ACCOUNT_ID,
                '{file_upload_status}' => FileUploadEntity::COLUMN_STATUS,
                '{preference_account_id}' => UserNotificationPreferencesEntity::COLUMN_ACCOUNT_ID,
                '{account_user_account_id}' => AccountUserEntity::COLUMN_ACCOUNT_ID,
                '{account_id}' => AccountEntity::COLUMN_ID,
                '{file_uploads}' => FileUploadEntity::TABLE,
                '{preferences}' => UserNotificationPreferencesEntity::TABLE,
                '{account_users}' => AccountUserEntity::TABLE,
                '{accounts}' => AccountEntity::TABLE,
            ],
        );

        $ids = $connection->fetchFirstColumn(
            $sql,
            [
                'completed' => FileUploadStatusEnum::Completed->value,
                'cursor' => DoctrineUuidUtils::toDatabaseValue($cursor, $platform),
                'limit' => $limit,
            ],
            [
                'completed' => ParameterType::STRING,
                'cursor' => DoctrineUuidUtils::bindingType(),
                'limit' => ParameterType::INTEGER,
            ],
        );

        return DoctrineUuidUtils::binaryToStringArray($ids, $platform);
    }
}
