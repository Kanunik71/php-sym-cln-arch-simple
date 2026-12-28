<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Query\TaskGroup;

use App\Infrastructure\Persistence\Doctrine\Entity\TaskGroupEntity;
use App\Infrastructure\Persistence\Doctrine\SoftDelete\SoftDeleteQueryTrait;
use App\Infrastructure\Persistence\Doctrine\Utils\DoctrineLockUtils;
use App\Infrastructure\Persistence\Doctrine\Utils\DoctrineUuidUtils;
use App\Shared\Utils\ArrayUtils;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Symfony\Component\Uid\Uuid;

/**
 * Loads TaskGroupEntity root only — ownerId is a scalar column (no owner join).
 * All regular queries are scoped to an active account and exclude soft-deleted groups.
 */
final readonly class TaskGroupEntityFetcher
{
    use SoftDeleteQueryTrait;

    private const ALIAS = 'tg';

    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function findById(string $id, string $accountId): ?TaskGroupEntity
    {
        /** @var TaskGroupEntity|null $entity */
        $entity = $this->baseQuery($accountId)
            ->andWhere(self::ALIAS.'.'.TaskGroupEntity::FIELD_ID.' = :id')
            ->setParameter('id', Uuid::fromString($id), 'uuid')
            ->getQuery()
            ->getOneOrNullResult();

        return $entity;
    }

    /**
     * @param list<string> $ids
     *
     * @return list<TaskGroupEntity>
     */
    public function listByIds(array $ids, string $accountId): array
    {
        if ($ids === []) {
            return [];
        }

        $ids = ArrayUtils::uniquePreservingOrder($ids);
        $qb = $this->baseQuery($accountId);
        $orX = $qb->expr()->orX();

        foreach ($ids as $index => $id) {
            $param = 'id'.$index;
            $orX->add(self::ALIAS.'.'.TaskGroupEntity::FIELD_ID.' = :'.$param);
            $qb->setParameter($param, Uuid::fromString($id), 'uuid');
        }

        /** @var list<TaskGroupEntity> $entities */
        $entities = $qb
            ->andWhere($orX)
            ->getQuery()
            ->getResult();

        return $entities;
    }

    /**
     * @param list<string> $ids
     *
     * @return list<TaskGroupEntity>
     */
    public function lockForUpdateByIds(array $ids, string $accountId): array
    {
        $this->lockRows($ids, $accountId, 'FOR UPDATE');

        return $this->listByIds($ids, $accountId);
    }

    /**
     * @param list<string> $ids
     *
     * @return list<TaskGroupEntity>
     */
    public function lockForKeyShareByIds(array $ids, string $accountId): array
    {
        $this->lockRows($ids, $accountId, 'FOR KEY SHARE');

        return $this->listByIds($ids, $accountId);
    }

    /**
     * Reads a batch before the given cursor, ordered by id descending.
     *
     * Keyset (seek) pagination: the cursor is the id of the first row of the
     * previous batch. Unlike OFFSET it does not re-scan and discard the
     * skipped rows, so a full traversal stays linear in the number of rows.
     *
     * Ids are UUID v7 and therefore grow with creation time, so descending
     * order by id is descending order by creation time.
     *
     * @return list<TaskGroupEntity>
     */
    public function listBatchBefore(string $beforeId, string $accountId, int $limit): array
    {
        /** @var list<TaskGroupEntity> $entities */
        $entities = $this->baseQuery($accountId)
            ->andWhere(self::ALIAS.'.'.TaskGroupEntity::FIELD_ID.' < :beforeId')
            ->setParameter('beforeId', Uuid::fromString($beforeId), 'uuid')
            ->orderBy(self::ALIAS.'.'.TaskGroupEntity::FIELD_ID, 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return $entities;
    }

    /**
     * @param list<string> $ids
     */
    private function lockRows(array $ids, string $accountId, string $clause): void
    {
        if ($ids === []) {
            return;
        }

        $ids = ArrayUtils::uniqueSorted($ids);
        $connection = $this->entityManager->getConnection();
        DoctrineLockUtils::assertTransactionActive($connection);
        $platform = $connection->getDatabasePlatform();
        [$placeholders, $params, $types] = DoctrineUuidUtils::expandInList($ids, $platform, 'lockId');
        $params['lockAccountId'] = DoctrineUuidUtils::toDatabaseValue($accountId, $platform);
        $types['lockAccountId'] = DoctrineUuidUtils::bindingType();

        $sql = strtr(
            'SELECT {id} FROM {table} WHERE {id} IN ({placeholders}) AND {account_id} = :lockAccountId AND {deleted_at} IS NULL ORDER BY {id} {clause}',
            [
                '{id}' => TaskGroupEntity::COLUMN_ID,
                '{table}' => TaskGroupEntity::TABLE,
                '{account_id}' => TaskGroupEntity::COLUMN_ACCOUNT_ID,
                '{deleted_at}' => TaskGroupEntity::COLUMN_DELETED_AT,
                '{placeholders}' => implode(', ', $placeholders),
                '{clause}' => $clause,
            ],
        );

        $connection->fetchFirstColumn($sql, $params, $types);
    }

    private function baseQuery(string $accountId): QueryBuilder
    {
        return $this->applyNotDeleted(
            $this->entityManager->createQueryBuilder()
                ->select(self::ALIAS)
                ->from(TaskGroupEntity::class, self::ALIAS)
                ->andWhere(self::ALIAS.'.'.TaskGroupEntity::FIELD_ACCOUNT_ID.' = :accountId')
                ->setParameter('accountId', Uuid::fromString($accountId), 'uuid'),
            self::ALIAS,
            TaskGroupEntity::FIELD_DELETED_AT,
        );
    }
}
