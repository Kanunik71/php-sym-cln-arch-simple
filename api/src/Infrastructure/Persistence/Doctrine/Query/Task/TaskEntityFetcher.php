<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Query\Task;

use App\Application\Model\Common\PaginationModel;
use App\Infrastructure\Persistence\Doctrine\Entity\TaskEntity;
use App\Infrastructure\Persistence\Doctrine\Entity\TaskUserEntity;
use App\Infrastructure\Persistence\Doctrine\Query\Common\DoctrinePaginationApplier;
use App\Infrastructure\Persistence\Doctrine\SoftDelete\SoftDeleteQueryTrait;
use App\Infrastructure\Persistence\Doctrine\Utils\DoctrineLockUtils;
use App\Infrastructure\Persistence\Doctrine\Utils\DoctrineUuidUtils;
use App\Shared\Utils\ArrayUtils;
use App\Shared\Utils\UidUtils;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Symfony\Component\Uid\Uuid;

/**
 * Loads TaskEntity with the associations the caller needs (no lazy follow-up for Mapper).
 *
 * All regular queries are scoped to an active account and exclude soft-deleted tasks.
 *
 * - Light (`findById` / `listByIds`): root only — parentId and ownerId are scalar columns.
 * - View (`findViewById` / `listViewPageByUserId`): taskUsers (userId scalar on TaskUser).
 * Inverse children / assets / taskGroups are not loaded here.
 */
final readonly class TaskEntityFetcher
{
    use SoftDeleteQueryTrait;

    private const ALIAS = 't';

    private const ALIAS_TASK_USER = 'tu';

    public function __construct(
        private EntityManagerInterface $entityManager,
        private DoctrinePaginationApplier $paginationApplier,
    ) {
    }

    public function findById(string $id, string $accountId): ?TaskEntity
    {
        /** @var TaskEntity|null $entity */
        $entity = $this->baseQuery($accountId)
            ->andWhere(self::ALIAS.'.'.TaskEntity::FIELD_ID.' = :id')
            ->setParameter('id', Uuid::fromString($id), 'uuid')
            ->getQuery()
            ->getOneOrNullResult();

        return $entity;
    }

    public function findViewById(string $id, ?string $accountId = null): ?TaskEntity
    {
        /** @var list<TaskEntity> $entities */
        $entities = $this->viewQuery($accountId)
            ->andWhere(self::ALIAS.'.'.TaskEntity::FIELD_ID.' = :id')
            ->setParameter('id', Uuid::fromString($id), 'uuid')
            ->getQuery()
            ->getResult();

        return $this->uniqueById($entities)[0] ?? null;
    }

    /**
     * @param list<string> $ids
     *
     * @return list<TaskEntity>
     */
    public function listViewByIds(array $ids, ?string $accountId = null): array
    {
        if ($ids === []) {
            return [];
        }

        $ids = ArrayUtils::uniquePreservingOrder($ids);
        $qb = $this->viewQuery($accountId);
        $orX = $qb->expr()->orX();

        foreach ($ids as $index => $id) {
            $param = 'viewId'.$index;
            $orX->add(self::ALIAS.'.'.TaskEntity::FIELD_ID.' = :'.$param);
            $qb->setParameter($param, Uuid::fromString($id), 'uuid');
        }

        /** @var list<TaskEntity> $entities */
        $entities = $qb
            ->andWhere($orX)
            ->getQuery()
            ->getResult();

        return $this->uniqueById($entities);
    }

    /**
     * @param list<string> $ids
     *
     * @return list<TaskEntity>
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
            $orX->add(self::ALIAS.'.'.TaskEntity::FIELD_ID.' = :'.$param);
            $qb->setParameter($param, Uuid::fromString($id), 'uuid');
        }

        /** @var list<TaskEntity> $entities */
        $entities = $qb
            ->andWhere($orX)
            ->getQuery()
            ->getResult();

        return $entities;
    }

    /**
     * @param list<string> $ids
     *
     * @return list<TaskEntity>
     */
    public function lockForUpdateByIds(array $ids, string $accountId): array
    {
        $this->lockRows($ids, $accountId, 'FOR UPDATE');

        return $this->listByIds($ids, $accountId);
    }

    /**
     * @param list<string> $ids
     *
     * @return list<TaskEntity>
     */
    public function lockForKeyShareByIds(array $ids, string $accountId): array
    {
        $this->lockRows($ids, $accountId, 'FOR KEY SHARE');

        return $this->listByIds($ids, $accountId);
    }

    public function countVisibleToUser(string $accountId, string $userId): int
    {
        $count = $this->baseQuery($accountId)
            ->select('COUNT('.self::ALIAS.'.'.TaskEntity::FIELD_ID.')')
            ->andWhere($this->visibleToUserExistsDql())
            ->setParameter('userId', Uuid::fromString($userId), 'uuid')
            ->getQuery()
            ->getSingleScalarResult();

        return (int) $count;
    }

    /**
     * Page of view entities. Limit applies to tasks, not joined task_users rows.
     *
     * @return list<TaskEntity>
     */
    public function listViewPageByUserId(string $accountId, string $userId, PaginationModel $pagination): array
    {
        $qb = $this->baseQuery($accountId)
            ->andWhere($this->visibleToUserExistsDql())
            ->setParameter('userId', Uuid::fromString($userId), 'uuid')
            ->orderBy(self::ALIAS.'.'.TaskEntity::FIELD_CREATED_AT, 'DESC')
            ->addOrderBy(self::ALIAS.'.'.TaskEntity::FIELD_ID, 'DESC');

        $this->paginationApplier->applyLimit($qb, $pagination);

        /** @var list<TaskEntity> $page */
        $page = $qb->getQuery()->getResult();

        if ($page === []) {
            return [];
        }

        $ids = array_map(
            static fn (TaskEntity $entity): string => UidUtils::toString($entity->getId()),
            $page,
        );

        return $this->listViewsByIdsInOrder($ids, $accountId);
    }

    /**
     * @param list<string> $ids
     *
     * @return list<TaskEntity>
     */
    private function listViewsByIdsInOrder(array $ids, string $accountId): array
    {
        $qb = $this->viewQuery($accountId);
        $orX = $qb->expr()->orX();

        foreach ($ids as $index => $id) {
            $param = 'viewId'.$index;
            $orX->add(self::ALIAS.'.'.TaskEntity::FIELD_ID.' = :'.$param);
            $qb->setParameter($param, Uuid::fromString($id), 'uuid');
        }

        /** @var list<TaskEntity> $entities */
        $entities = $qb
            ->andWhere($orX)
            ->getQuery()
            ->getResult();

        $byId = [];

        foreach ($this->uniqueById($entities) as $entity) {
            $byId[UidUtils::toString($entity->getId())] = $entity;
        }

        $ordered = [];

        foreach ($ids as $id) {
            if (isset($byId[$id])) {
                $ordered[] = $byId[$id];
            }
        }

        return $ordered;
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
                '{id}' => TaskEntity::COLUMN_ID,
                '{table}' => TaskEntity::TABLE,
                '{account_id}' => TaskEntity::COLUMN_ACCOUNT_ID,
                '{deleted_at}' => TaskEntity::COLUMN_DELETED_AT,
                '{placeholders}' => implode(', ', $placeholders),
                '{clause}' => $clause,
            ],
        );

        $connection->fetchFirstColumn($sql, $params, $types);
    }

    private function visibleToUserExistsDql(): string
    {
        return 'EXISTS (
                    SELECT 1 FROM '.TaskUserEntity::class.' ftu
                    WHERE ftu.'.TaskUserEntity::FIELD_TASK.' = '.self::ALIAS.'
                      AND ftu.'.TaskUserEntity::FIELD_USER_ID.' = :userId
                ) OR NOT EXISTS (
                    SELECT 1 FROM '.TaskUserEntity::class.' ftu2
                    WHERE ftu2.'.TaskUserEntity::FIELD_TASK.' = '.self::ALIAS.'
                )';
    }

    private function baseQuery(?string $accountId = null): QueryBuilder
    {
        $qb = $this->applyNotDeleted(
            $this->entityManager->createQueryBuilder()
                ->select(self::ALIAS)
                ->from(TaskEntity::class, self::ALIAS),
            self::ALIAS,
            TaskEntity::FIELD_DELETED_AT,
        );

        if ($accountId !== null) {
            $qb
                ->andWhere(self::ALIAS.'.'.TaskEntity::FIELD_ACCOUNT_ID.' = :accountId')
                ->setParameter('accountId', Uuid::fromString($accountId), 'uuid');
        }

        return $qb;
    }

    private function viewQuery(?string $accountId = null): QueryBuilder
    {
        return $this->baseQuery($accountId)
            ->addSelect(self::ALIAS_TASK_USER)
            ->leftJoin(self::ALIAS.'.'.TaskEntity::FIELD_TASK_USERS, self::ALIAS_TASK_USER);
    }

    /**
     * @param list<TaskEntity> $entities
     *
     * @return list<TaskEntity>
     */
    private function uniqueById(array $entities): array
    {
        $unique = [];

        foreach ($entities as $entity) {
            $unique[UidUtils::toString($entity->getId())] = $entity;
        }

        return array_values($unique);
    }
}
