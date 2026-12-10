<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Repository;

use App\Application\Enum\Notification\NotificationTypeEnum;
use App\Application\Model\Notification\NotificationPreferenceModel;
use App\Application\Port\Notification\NotificationPreferenceRepositoryInterface;
use App\Infrastructure\Persistence\Doctrine\Entity\UserNotificationPreferenceEntity;
use App\Infrastructure\Persistence\Doctrine\Mapper\NotificationPreferenceMapper;
use App\Infrastructure\Persistence\Doctrine\Query\Notification\NotificationPreferenceEntityFetcher;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

final readonly class DoctrineNotificationPreferenceRepository implements NotificationPreferenceRepositoryInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private NotificationPreferenceMapper $mapper,
        private NotificationPreferenceEntityFetcher $entityFetcher,
    ) {
    }

    public function save(NotificationPreferenceModel $preference): NotificationPreferenceModel
    {
        $entity = $this->entityManager->find(
            UserNotificationPreferenceEntity::class,
            Uuid::fromString($preference->id),
        );

        $entity = $this->mapper->toEntity($preference, $entity);
        $this->entityManager->persist($entity);
        $this->flushIfNotInTransaction();

        return $this->mapper->toModel($entity);
    }

    public function findByOwnerIdAndType(string $ownerId, NotificationTypeEnum $type): ?NotificationPreferenceModel
    {
        $entity = $this->entityFetcher->findByOwnerIdAndType($ownerId, $type);

        return $entity !== null ? $this->mapper->toModel($entity) : null;
    }

    public function listByOwnerId(string $ownerId): array
    {
        return $this->mapper->toModelArray($this->entityFetcher->listByOwnerId($ownerId));
    }

    public function delete(NotificationPreferenceModel $preference): void
    {
        $entity = $this->entityManager->find(
            UserNotificationPreferenceEntity::class,
            Uuid::fromString($preference->id),
        );

        if ($entity === null) {
            return;
        }

        $this->entityManager->remove($entity);
        $this->flushIfNotInTransaction();
    }

    private function flushIfNotInTransaction(): void
    {
        if (!$this->entityManager->getConnection()->isTransactionActive()) {
            $this->entityManager->flush();
        }
    }
}
