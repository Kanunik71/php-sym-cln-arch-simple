<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Query\User;

use App\Infrastructure\Persistence\Doctrine\Entity\UserEntity;
use App\Infrastructure\Persistence\Doctrine\SoftDelete\SoftDeleteQueryTrait;
use App\Infrastructure\Persistence\Doctrine\Utils\DoctrineLockUtils;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use InvalidArgumentException;
use Symfony\Component\Uid\Uuid;

/**
 * Loads UserEntity root only — avatarFileId is a scalar column (no avatar join).
 * Inverse taskUsers is not part of Domain User — not loaded here.
 * Soft-deleted users are hidden from all regular queries.
 */
final readonly class UserEntityFetcher
{
    use SoftDeleteQueryTrait;

    private const ALIAS = 'u';

    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function findById(string $id): ?UserEntity
    {
        /** @var UserEntity|null $entity */
        $entity = $this->baseQuery()
            ->andWhere(self::ALIAS.'.'.UserEntity::FIELD_ID.' = :id')
            ->setParameter('id', Uuid::fromString($id), 'uuid')
            ->getQuery()
            ->getOneOrNullResult();

        return $entity;
    }

    public function findByEmail(string $email): ?UserEntity
    {
        /** @var UserEntity|null $entity */
        $entity = $this->baseQuery()
            ->andWhere(self::ALIAS.'.'.UserEntity::FIELD_EMAIL.' = :email')
            ->setParameter('email', $email)
            ->getQuery()
            ->getOneOrNullResult();

        return $entity;
    }

    /**
     * Checks the whole table including soft-deleted rows: users.email is
     * unique at the database level, so a deleted row still reserves the email
     * until it is purged.
     */
    public function existsByEmail(string $email): bool
    {
        $count = $this->entityManager->createQueryBuilder()
            ->select('COUNT('.self::ALIAS.'.'.UserEntity::FIELD_ID.')')
            ->from(UserEntity::class, self::ALIAS)
            ->where(self::ALIAS.'.'.UserEntity::FIELD_EMAIL.' = :email')
            ->setParameter('email', $email)
            ->getQuery()
            ->getSingleScalarResult();

        return (int) $count > 0;
    }

    /**
     * Maintenance lookup: soft-deleted row by id, bypassing the active-user filter.
     */
    public function findDeletedById(string $id): ?UserEntity
    {
        /** @var UserEntity|null $entity */
        $entity = $this->unfilteredBaseQuery()
            ->where(self::ALIAS.'.'.UserEntity::FIELD_ID.' = :id')
            ->andWhere(self::ALIAS.'.'.UserEntity::FIELD_DELETED_AT.' IS NOT NULL')
            ->setParameter('id', Uuid::fromString($id), 'uuid')
            ->getQuery()
            ->getOneOrNullResult();

        return $entity;
    }

    /**
     * Maintenance keyset walk over soft-deleted users, ordered by id ascending.
     *
     * @return list<UserEntity>
     */
    public function listDeletedBatch(string $cursor, int $limit): array
    {
        if ($limit < 1) {
            throw new InvalidArgumentException('Limit must be at least 1.');
        }

        /** @var list<UserEntity> $entities */
        $entities = $this->unfilteredBaseQuery()
            ->where(self::ALIAS.'.'.UserEntity::FIELD_DELETED_AT.' IS NOT NULL')
            ->andWhere(self::ALIAS.'.'.UserEntity::FIELD_ID.' > :cursor')
            ->setParameter('cursor', Uuid::fromString($cursor), 'uuid')
            ->orderBy(self::ALIAS.'.'.UserEntity::FIELD_ID, 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return $entities;
    }

    /**
     * @param list<string> $ids
     *
     * @return list<UserEntity>
     */
    public function listByIds(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $ids = array_values(array_unique($ids));
        $qb = $this->baseQuery();
        $orX = $qb->expr()->orX();

        foreach ($ids as $index => $id) {
            $param = 'id'.$index;
            $orX->add(self::ALIAS.'.'.UserEntity::FIELD_ID.' = :'.$param);
            $qb->setParameter($param, Uuid::fromString($id), 'uuid');
        }

        /** @var list<UserEntity> $entities */
        $entities = $qb
            ->andWhere($orX)
            ->getQuery()
            ->getResult();

        return $entities;
    }

    /**
     * @param list<string> $ids
     *
     * @return list<UserEntity>
     */
    public function lockForUpdateByIds(array $ids): array
    {
        DoctrineLockUtils::lockForUpdate(
            $this->entityManager,
            UserEntity::TABLE,
            UserEntity::COLUMN_ID,
            $ids,
        );

        return $this->listByIds($ids);
    }

    /**
     * @param list<string> $ids
     *
     * @return list<UserEntity>
     */
    public function lockForKeyShareByIds(array $ids): array
    {
        DoctrineLockUtils::lockForKeyShare(
            $this->entityManager,
            UserEntity::TABLE,
            UserEntity::COLUMN_ID,
            $ids,
        );

        return $this->listByIds($ids);
    }

    /**
     * QueryBuilder for criteria / pagination callers.
     * Root alias is always {@see self::ALIAS}.
     */
    public function createListQueryBuilder(): QueryBuilder
    {
        return $this->baseQuery();
    }

    public function rootAlias(): string
    {
        return self::ALIAS;
    }

    private function baseQuery(): QueryBuilder
    {
        return $this->applyNotDeleted(
            $this->unfilteredBaseQuery(),
            self::ALIAS,
            UserEntity::FIELD_DELETED_AT,
        );
    }

    private function unfilteredBaseQuery(): QueryBuilder
    {
        return $this->entityManager->createQueryBuilder()
            ->select(self::ALIAS)
            ->from(UserEntity::class, self::ALIAS);
    }
}
