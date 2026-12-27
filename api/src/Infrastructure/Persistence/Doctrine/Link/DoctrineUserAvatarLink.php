<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Link;

use App\Application\Port\User\UserAvatarLinkInterface;
use App\Infrastructure\Persistence\Doctrine\DoctrineIdentityMap;
use App\Infrastructure\Persistence\Doctrine\Entity\UserEntity;
use App\Infrastructure\Persistence\Doctrine\Utils\DoctrineUuidUtils;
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
        $fileIds = array_values(array_unique($fileIds));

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
}
