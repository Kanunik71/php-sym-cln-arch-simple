<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Query\File;

use App\Infrastructure\Persistence\Doctrine\Entity\FileEntity;
use App\Infrastructure\Persistence\Doctrine\SoftDelete\SoftDeleteQueryTrait;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Symfony\Component\Uid\Uuid;

/**
 * Loads FileEntity root only — accountId/ownerId are scalar columns (no joins).
 * Soft-deleted files are hidden from all regular queries and locks.
 */
final readonly class FileEntityFetcher
{
    use SoftDeleteQueryTrait;

    private const ALIAS = 'f';

    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function findById(string $id): ?FileEntity
    {
        /** @var FileEntity|null $entity */
        $entity = $this->baseQuery()
            ->andWhere(self::ALIAS.'.'.FileEntity::FIELD_ID.' = :id')
            ->setParameter('id', Uuid::fromString($id), 'uuid')
            ->getQuery()
            ->getOneOrNullResult();

        return $entity;
    }

    /**
     * Locks the given active file rows FOR UPDATE inside the current transaction,
     * ordered by id so acquisition order is deterministic. Locks are global by id
     * (scope is checked by the use case after the lock returns the model).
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
            ->andWhere($orX)
            ->orderBy(self::ALIAS.'.'.FileEntity::FIELD_ID, 'ASC')
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->getResult();

        return $entities;
    }

    private function baseQuery(): QueryBuilder
    {
        return $this->applyNotDeleted(
            $this->entityManager->createQueryBuilder()
                ->select(self::ALIAS)
                ->from(FileEntity::class, self::ALIAS),
            self::ALIAS,
            FileEntity::FIELD_DELETED_AT,
        );
    }
}
