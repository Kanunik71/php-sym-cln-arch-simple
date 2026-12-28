<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Repository;

use App\Application\Model\Notification\NotificationPreferenceModel;
use App\Application\Model\Notification\NotificationPreferencesModel;
use App\Application\Port\Notification\NotificationPreferenceRepositoryInterface;
use App\Infrastructure\Persistence\Doctrine\DoctrineIdentityMap;
use App\Infrastructure\Persistence\Doctrine\Entity\UserNotificationPreferencesEntity;
use App\Infrastructure\Persistence\Doctrine\Mapper\NotificationPreferenceMapper;
use App\Infrastructure\Persistence\Doctrine\Query\Notification\NotificationPreferenceEntityFetcher;
use App\Infrastructure\Persistence\Doctrine\Utils\DoctrineUuidUtils;
use DateTimeImmutable;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;
use Symfony\Component\Uid\Uuid;

final readonly class DoctrineNotificationPreferenceRepository implements NotificationPreferenceRepositoryInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private NotificationPreferenceMapper $mapper,
        private NotificationPreferenceEntityFetcher $entityFetcher,
        private DoctrineIdentityMap $identityMap,
    ) {
    }

    public function save(NotificationPreferencesModel $preferences): NotificationPreferencesModel
    {
        $entity = $this->entityManager->find(
            UserNotificationPreferencesEntity::class,
            Uuid::fromString($preferences->id),
        );

        $entity = $this->mapper->toEntity($preferences, $entity);
        $this->entityManager->persist($entity);

        return $this->mapper->toModel($entity);
    }

    public function findByOwnerId(string $ownerId, string $accountId): ?NotificationPreferencesModel
    {
        $entity = $this->entityFetcher->findByOwnerId($ownerId, $accountId);

        return $entity !== null ? $this->mapper->toModel($entity) : null;
    }

    /**
     * @param list<NotificationPreferenceModel> $defaults
     * @param list<NotificationPreferenceModel> $updates
     */
    public function merge(
        string $ownerId,
        string $accountId,
        array $defaults,
        array $updates,
    ): ?NotificationPreferencesModel {
        $sql = strtr(
            <<<'SQL'
                UPDATE {table}
                SET {preferences} = (CAST(:defaults AS jsonb) || {preferences}) || CAST(:updates AS jsonb),
                    {updated_at} = :now
                WHERE {user_id} = :ownerId
                  AND {account_id} = :accountId
                RETURNING {id}
                SQL,
            [
                '{table}' => UserNotificationPreferencesEntity::TABLE,
                '{preferences}' => UserNotificationPreferencesEntity::COLUMN_PREFERENCES,
                '{updated_at}' => UserNotificationPreferencesEntity::COLUMN_UPDATED_AT,
                '{user_id}' => UserNotificationPreferencesEntity::COLUMN_USER_ID,
                '{account_id}' => UserNotificationPreferencesEntity::COLUMN_ACCOUNT_ID,
                '{id}' => UserNotificationPreferencesEntity::COLUMN_ID,
            ],
        );

        $connection = $this->entityManager->getConnection();
        $platform = $connection->getDatabasePlatform();

        $id = $connection->fetchOne(
            $sql,
            [
                'defaults' => $this->mapper->toStorageJson($defaults),
                'updates' => $this->mapper->toStorageJson($updates),
                'now' => new DateTimeImmutable(),
                'ownerId' => DoctrineUuidUtils::toDatabaseValue($ownerId, $platform),
                'accountId' => DoctrineUuidUtils::toDatabaseValue($accountId, $platform),
            ],
            [
                'defaults' => ParameterType::STRING,
                'updates' => ParameterType::STRING,
                'now' => Types::DATETIME_IMMUTABLE,
                'ownerId' => DoctrineUuidUtils::bindingType(),
                'accountId' => DoctrineUuidUtils::bindingType(),
            ],
        );

        if ($id === false) {
            return null;
        }

        if (!is_string($id)) {
            throw new LogicException('Notification preferences id must be a UUID string.');
        }

        $this->identityMap->forget(UserNotificationPreferencesEntity::class, $id);

        $entity = $this->entityFetcher->findByOwnerId($ownerId, $accountId);

        return $entity !== null ? $this->mapper->toModel($entity) : null;
    }

    public function deleteByOwnerIdAndAccountId(string $ownerId, string $accountId): void
    {
        $sql = strtr(
            <<<'SQL'
                DELETE FROM {table}
                WHERE {user_id} = :ownerId
                  AND {account_id} = :accountId
                RETURNING {id}
                SQL,
            [
                '{table}' => UserNotificationPreferencesEntity::TABLE,
                '{user_id}' => UserNotificationPreferencesEntity::COLUMN_USER_ID,
                '{account_id}' => UserNotificationPreferencesEntity::COLUMN_ACCOUNT_ID,
                '{id}' => UserNotificationPreferencesEntity::COLUMN_ID,
            ],
        );

        $connection = $this->entityManager->getConnection();
        $platform = $connection->getDatabasePlatform();

        $ids = $connection->fetchFirstColumn(
            $sql,
            [
                'ownerId' => DoctrineUuidUtils::toDatabaseValue($ownerId, $platform),
                'accountId' => DoctrineUuidUtils::toDatabaseValue($accountId, $platform),
            ],
            [
                'ownerId' => DoctrineUuidUtils::bindingType(),
                'accountId' => DoctrineUuidUtils::bindingType(),
            ],
        );

        $this->forgetDeleted($ids);
    }

    public function deleteAllForAccount(string $accountId): void
    {
        $sql = strtr(
            'DELETE FROM {table} WHERE {account_id} = :accountId RETURNING {id}',
            [
                '{table}' => UserNotificationPreferencesEntity::TABLE,
                '{account_id}' => UserNotificationPreferencesEntity::COLUMN_ACCOUNT_ID,
                '{id}' => UserNotificationPreferencesEntity::COLUMN_ID,
            ],
        );

        $connection = $this->entityManager->getConnection();
        $platform = $connection->getDatabasePlatform();

        $ids = $connection->fetchFirstColumn(
            $sql,
            ['accountId' => DoctrineUuidUtils::toDatabaseValue($accountId, $platform)],
            ['accountId' => DoctrineUuidUtils::bindingType()],
        );

        $this->forgetDeleted($ids);
    }

    public function deleteAllForUser(string $ownerId): void
    {
        $sql = strtr(
            'DELETE FROM {table} WHERE {user_id} = :ownerId RETURNING {id}',
            [
                '{table}' => UserNotificationPreferencesEntity::TABLE,
                '{user_id}' => UserNotificationPreferencesEntity::COLUMN_USER_ID,
                '{id}' => UserNotificationPreferencesEntity::COLUMN_ID,
            ],
        );

        $connection = $this->entityManager->getConnection();
        $platform = $connection->getDatabasePlatform();

        $ids = $connection->fetchFirstColumn(
            $sql,
            ['ownerId' => DoctrineUuidUtils::toDatabaseValue($ownerId, $platform)],
            ['ownerId' => DoctrineUuidUtils::bindingType()],
        );

        $this->forgetDeleted($ids);
    }

    /**
     * @param list<mixed> $ids
     */
    private function forgetDeleted(array $ids): void
    {
        foreach ($ids as $id) {
            if (!is_string($id)) {
                throw new LogicException('Notification preferences id must be a UUID string.');
            }

            $this->identityMap->forget(UserNotificationPreferencesEntity::class, $id);
        }
    }
}
