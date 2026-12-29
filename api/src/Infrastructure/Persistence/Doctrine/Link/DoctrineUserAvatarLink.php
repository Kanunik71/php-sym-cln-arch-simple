<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Link;

use App\Application\Port\User\UserAvatarLinkInterface;
use App\Infrastructure\Persistence\Doctrine\DoctrineIdentityMap;
use App\Infrastructure\Persistence\Doctrine\Entity\FileEntity;
use App\Infrastructure\Persistence\Doctrine\Entity\UserEntity;
use App\Infrastructure\Persistence\Doctrine\Utils\DoctrineUuidUtils;
use App\Shared\Utils\ArrayUtils;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;

final readonly class DoctrineUserAvatarLink implements UserAvatarLinkInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private DoctrineIdentityMap $identityMap,
    ) {
    }

    public function clearByFileIds(array $fileIds): void
    {
        $fileIds = ArrayUtils::uniquePreservingOrder($fileIds);

        if ($fileIds === []) {
            return;
        }

        $connection = $this->entityManager->getConnection();
        $platform = $connection->getDatabasePlatform();
        [$placeholders, $params, $types] = DoctrineUuidUtils::expandInList($fileIds, $platform, 'avatarFileId');

        $sql = strtr(
            'UPDATE {table} SET {avatar_file_id} = NULL WHERE {avatar_file_id} IN ({placeholders}) RETURNING {id}',
            [
                '{table}' => UserEntity::TABLE,
                '{avatar_file_id}' => UserEntity::COLUMN_AVATAR_FILE_ID,
                '{id}' => UserEntity::COLUMN_ID,
                '{placeholders}' => implode(', ', $placeholders),
            ],
        );

        $binaryIds = $connection->fetchFirstColumn($sql, $params, $types);
        $ids = DoctrineUuidUtils::binaryToStringArray($binaryIds, $platform);

        foreach ($ids as $id) {
            $this->identityMap->forget(UserEntity::class, $id);
        }
    }

    public function clearOrphanedBatch(int $limit): int
    {
        $connection = $this->entityManager->getConnection();
        $platform = $connection->getDatabasePlatform();

        $sql = strtr(
            <<<'SQL'
                WITH batch AS (
                    SELECT u.{id}
                    FROM {table} u
                    WHERE u.{avatar_file_id} IS NOT NULL
                      AND NOT EXISTS (
                          SELECT 1 FROM {files} f
                          WHERE f.{file_id} = u.{avatar_file_id} AND f.{file_deleted_at} IS NULL
                      )
                    ORDER BY u.{id}
                    LIMIT :limit
                    FOR UPDATE SKIP LOCKED
                )
                UPDATE {table} u
                SET {avatar_file_id} = NULL
                FROM batch b
                WHERE u.{id} = b.{id}
                RETURNING u.{id}
                SQL,
            [
                '{table}' => UserEntity::TABLE,
                '{id}' => UserEntity::COLUMN_ID,
                '{avatar_file_id}' => UserEntity::COLUMN_AVATAR_FILE_ID,
                '{files}' => FileEntity::TABLE,
                '{file_id}' => FileEntity::COLUMN_ID,
                '{file_deleted_at}' => FileEntity::COLUMN_DELETED_AT,
            ],
        );

        $binaryIds = $connection->fetchFirstColumn($sql, ['limit' => $limit], ['limit' => ParameterType::INTEGER]);
        $ids = DoctrineUuidUtils::binaryToStringArray($binaryIds, $platform);

        foreach ($ids as $id) {
            $this->identityMap->forget(UserEntity::class, $id);
        }

        return count($ids);
    }
}
