<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Query\File;

use App\Infrastructure\Persistence\Doctrine\Entity\FileEntity;
use App\Infrastructure\Persistence\Doctrine\Utils\DoctrineLockUtils;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use InvalidArgumentException;
use Symfony\Component\Uid\Uuid;

/**
 * Loads FileEntity root only — ownerId is a scalar column (no owner join).
 */
final readonly class FileEntityFetcher
{
    private const ALIAS = 'f';

    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function findById(string $id): ?FileEntity
    {
        /** @var FileEntity|null $entity */
        $entity = $this->baseQuery()
            ->where(self::ALIAS.'.'.FileEntity::FIELD_ID.' = :id')
            ->setParameter('id', Uuid::fromString($id), 'uuid')
            ->getQuery()
            ->getOneOrNullResult();

        return $entity;
    }

    /**
     * @param list<string> $ids
     *
     * @return list<FileEntity>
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
            $orX->add(self::ALIAS.'.'.FileEntity::FIELD_ID.' = :'.$param);
            $qb->setParameter($param, Uuid::fromString($id), 'uuid');
        }

        /** @var list<FileEntity> $entities */
        $entities = $qb
            ->where($orX)
            ->getQuery()
            ->getResult();

        return $entities;
    }

    /**
     * Locks the given file rows FOR UPDATE inside the current transaction,
     * ordered by id so acquisition order is deterministic.
     *
     * @param list<string> $ids
     *
     * @return list<FileEntity>
     */
    public function lockForUpdateByIds(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $qb = $this->baseQuery();
        $orX = $qb->expr()->orX();

        foreach ($ids as $index => $id) {
            $param = 'lockId'.$index;
            $orX->add(self::ALIAS.'.'.FileEntity::FIELD_ID.' = :'.$param);
            $qb->setParameter($param, Uuid::fromString($id), 'uuid');
        }

        /** @var list<FileEntity> $entities */
        $entities = $qb
            ->where($orX)
            ->orderBy(self::ALIAS.'.'.FileEntity::FIELD_ID, 'ASC')
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->getResult();

        return $entities;
    }

    /**
     * Locks the given file rows FOR KEY SHARE inside the current transaction
     * (blocks delete/PK update, allows ordinary updates), ordered by id.
     *
     * @param list<string> $ids
     *
     * @return list<FileEntity>
     */
    public function lockForKeyShareByIds(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        DoctrineLockUtils::lockForKeyShare(
            $this->entityManager,
            FileEntity::TABLE,
            FileEntity::COLUMN_ID,
            $ids,
        );

        $ids = array_values(array_unique($ids));
        sort($ids, SORT_STRING);

        return $this->listByIds($ids);
    }

    /** @return list<FileEntity> */
    public function listByOwnerId(string $ownerId): array
    {
        /** @var list<FileEntity> $entities */
        $entities = $this->baseQuery()
            ->where(self::ALIAS.'.'.FileEntity::FIELD_OWNER_ID.' = :ownerId')
            ->setParameter('ownerId', Uuid::fromString($ownerId), 'uuid')
            ->getQuery()
            ->getResult();

        return $entities;
    }

    /**
     * Keyset batch of files owned by the user, ordered by id ascending.
     *
     * @return list<FileEntity>
     */
    public function listByOwnerIdBatch(string $ownerId, string $cursor, int $limit): array
    {
        if ($limit < 1) {
            throw new InvalidArgumentException('Limit must be at least 1.');
        }

        /** @var list<FileEntity> $entities */
        $entities = $this->baseQuery()
            ->where(self::ALIAS.'.'.FileEntity::FIELD_OWNER_ID.' = :ownerId')
            ->andWhere(self::ALIAS.'.'.FileEntity::FIELD_ID.' > :cursor')
            ->setParameter('ownerId', Uuid::fromString($ownerId), 'uuid')
            ->setParameter('cursor', Uuid::fromString($cursor), 'uuid')
            ->orderBy(self::ALIAS.'.'.FileEntity::FIELD_ID, 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return $entities;
    }

    private function baseQuery(): QueryBuilder
    {
        return $this->entityManager->createQueryBuilder()
            ->select(self::ALIAS)
            ->from(FileEntity::class, self::ALIAS);
    }
}
