<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Query\Notification;

use App\Infrastructure\Persistence\Doctrine\Entity\UserNotificationPreferencesEntity;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Symfony\Component\Uid\Uuid;

/**
 * Loads the UserNotificationPreferencesEntity root only — userId is a scalar column (no user join).
 */
final readonly class NotificationPreferenceEntityFetcher
{
    private const ALIAS = 'p';

    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function findByOwnerId(string $ownerId, string $accountId): ?UserNotificationPreferencesEntity
    {
        /** @var UserNotificationPreferencesEntity|null $entity */
        $entity = $this->baseQuery()
            ->andWhere(self::ALIAS.'.'.UserNotificationPreferencesEntity::FIELD_USER_ID.' = :ownerId')
            ->andWhere(self::ALIAS.'.'.UserNotificationPreferencesEntity::FIELD_ACCOUNT_ID.' = :accountId')
            ->setParameter('ownerId', Uuid::fromString($ownerId), 'uuid')
            ->setParameter('accountId', Uuid::fromString($accountId), 'uuid')
            ->getQuery()
            ->getOneOrNullResult();

        return $entity;
    }

    private function baseQuery(): QueryBuilder
    {
        return $this->entityManager->createQueryBuilder()
            ->select(self::ALIAS)
            ->from(UserNotificationPreferencesEntity::class, self::ALIAS);
    }
}
