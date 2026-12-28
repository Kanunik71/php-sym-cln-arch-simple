<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Reference;

use App\Infrastructure\Persistence\Doctrine\Entity\UserEntity;
use App\Infrastructure\Persistence\Doctrine\Utils\DoctrineUuidUtils;
use Doctrine\ORM\EntityManagerInterface;

final readonly class UserAvatarReferenceProvider implements FileReferenceProviderInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function isReferenced(string $fileId): bool
    {
        $connection = $this->entityManager->getConnection();
        $platform = $connection->getDatabasePlatform();

        $sql = strtr(
            'SELECT 1 FROM {users} u WHERE u.{avatar_file_id} = :fileId AND u.{deleted_at} IS NULL LIMIT 1',
            [
                '{users}' => UserEntity::TABLE,
                '{avatar_file_id}' => UserEntity::COLUMN_AVATAR_FILE_ID,
                '{deleted_at}' => UserEntity::COLUMN_DELETED_AT,
            ],
        );

        $exists = $connection->fetchOne(
            $sql,
            ['fileId' => DoctrineUuidUtils::toDatabaseValue($fileId, $platform)],
            ['fileId' => DoctrineUuidUtils::bindingType()],
        );

        return $exists !== false && $exists !== null;
    }
}
