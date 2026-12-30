<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Query\Asset;

use App\Application\Model\Common\PaginationModel;
use App\Infrastructure\Persistence\Doctrine\Entity\AssetEntity;
use App\Infrastructure\Persistence\Doctrine\Entity\TaskEntity;
use App\Infrastructure\Persistence\Doctrine\Query\Common\DoctrinePaginationApplier;
use App\Infrastructure\Persistence\Doctrine\SoftDelete\SoftDeleteQueryTrait;
use App\Infrastructure\Persistence\Doctrine\Utils\DoctrineLockUtils;
use App\Shared\Utils\ArrayUtils;
use App\Shared\Utils\UidUtils;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Symfony\Component\Uid\Uuid;

/**
 * Loads AssetEntity with the associations the caller needs (no lazy follow-up for Mapper).
 *
 * - Light (`findById`): root only — accountId/ownerId are scalar columns.
 * - View (`findViewById` / `listViewPageByOwnerId` / `listViewByTaskId`): tasks + assetFiles + owner.
 * - Detail (`findDetailById`): same as view (task.parentId is scalar on Task).
 *
 * Soft-deleted assets are hidden from all regular queries.
 */
final readonly class AssetEntityFetcher
{
    use SoftDeleteQueryTrait;

    private const ALIAS = 'a';

    private const ALIAS_TASK = 't';

    private const ALIAS_ASSET_FILE = 'af';

    private const ALIAS_OWNER = 'o';

    private const ALIAS_FILTER_TASK = 'ft';

    public function __construct(
        private EntityManagerInterface $entityManager,
        private DoctrinePaginationApplier $paginationApplier,
    ) {
    }

    public function findById(string $id, string $accountId): ?AssetEntity
    {
        /** @var AssetEntity|null $entity */
        $entity = $this->baseQuery()
            ->andWhere(self::ALIAS.'.'.AssetEntity::FIELD_ID.' = :id')
            ->andWhere(self::ALIAS.'.'.AssetEntity::FIELD_ACCOUNT_ID.' = :accountId')
            ->setParameter('id', Uuid::fromString($id), 'uuid')
            ->setParameter('accountId', Uuid::fromString($accountId), 'uuid')
            ->getQuery()
            ->getOneOrNullResult();

        return $entity;
    }

    /**
     * @param list<string> $ids
     *
     * @return list<AssetEntity>
     */
    public function lockForUpdateByIds(array $ids): array
    {
        DoctrineLockUtils::lockForUpdate(
            $this->entityManager,
            AssetEntity::TABLE,
            AssetEntity::COLUMN_ID,
            $ids,
        );

        return $this->listByIds($ids);
    }

    /**
     * @param list<string> $ids
     *
     * @return list<AssetEntity>
     */
    public function lockForKeyShareByIds(array $ids): array
    {
        DoctrineLockUtils::lockForKeyShare(
            $this->entityManager,
            AssetEntity::TABLE,
            AssetEntity::COLUMN_ID,
            $ids,
        );

        return $this->listByIds($ids);
    }

    /**
     * @param list<string> $ids
     *
     * @return list<AssetEntity>
     */
    private function listByIds(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $ids = ArrayUtils::uniquePreservingOrder($ids);
        $qb = $this->baseQuery();
        $orX = $qb->expr()->orX();

        foreach ($ids as $index => $id) {
            $param = 'listId'.$index;
            $orX->add(self::ALIAS.'.'.AssetEntity::FIELD_ID.' = :'.$param);
            $qb->setParameter($param, Uuid::fromString($id), 'uuid');
        }

        /** @var list<AssetEntity> $entities */
        $entities = $qb
            ->andWhere($orX)
            ->getQuery()
            ->getResult();

        return $entities;
    }

    public function findViewById(string $id, string $accountId): ?AssetEntity
    {
        /** @var list<AssetEntity> $entities */
        $entities = $this->viewQuery()
            ->andWhere(self::ALIAS.'.'.AssetEntity::FIELD_ID.' = :id')
            ->andWhere(self::ALIAS.'.'.AssetEntity::FIELD_ACCOUNT_ID.' = :accountId')
            ->setParameter('id', Uuid::fromString($id), 'uuid')
            ->setParameter('accountId', Uuid::fromString($accountId), 'uuid')
            ->getQuery()
            ->getResult();

        $unique = $this->uniqueById($entities);

        return $unique[0] ?? null;
    }

    public function findDetailById(string $id, string $accountId): ?AssetEntity
    {
        return $this->findViewById($id, $accountId);
    }

    /** @return list<AssetEntity> */
    public function listByOwnerId(string $accountId, string $ownerId): array
    {
        /** @var list<AssetEntity> $entities */
        $entities = $this->baseQuery()
            ->andWhere(self::ALIAS.'.'.AssetEntity::FIELD_OWNER_ID.' = :ownerId')
            ->andWhere(self::ALIAS.'.'.AssetEntity::FIELD_ACCOUNT_ID.' = :accountId')
            ->setParameter('ownerId', Uuid::fromString($ownerId), 'uuid')
            ->setParameter('accountId', Uuid::fromString($accountId), 'uuid')
            ->orderBy(self::ALIAS.'.'.AssetEntity::FIELD_CREATED_AT, 'DESC')
            ->addOrderBy(self::ALIAS.'.'.AssetEntity::FIELD_ID, 'DESC')
            ->getQuery()
            ->getResult();

        return $entities;
    }

    public function countByOwnerId(string $accountId, string $ownerId): int
    {
        $count = $this->baseQuery()
            ->select('COUNT('.self::ALIAS.'.'.AssetEntity::FIELD_ID.')')
            ->andWhere(self::ALIAS.'.'.AssetEntity::FIELD_OWNER_ID.' = :ownerId')
            ->andWhere(self::ALIAS.'.'.AssetEntity::FIELD_ACCOUNT_ID.' = :accountId')
            ->setParameter('ownerId', Uuid::fromString($ownerId), 'uuid')
            ->setParameter('accountId', Uuid::fromString($accountId), 'uuid')
            ->getQuery()
            ->getSingleScalarResult();

        return (int) $count;
    }

    /**
     * Page of view entities. Limit applies to assets, not joined task/file rows.
     *
     * @return list<AssetEntity>
     */
    public function listViewPageByOwnerId(string $accountId, string $ownerId, PaginationModel $pagination): array
    {
        $qb = $this->baseQuery()
            ->andWhere(self::ALIAS.'.'.AssetEntity::FIELD_OWNER_ID.' = :ownerId')
            ->andWhere(self::ALIAS.'.'.AssetEntity::FIELD_ACCOUNT_ID.' = :accountId')
            ->setParameter('ownerId', Uuid::fromString($ownerId), 'uuid')
            ->setParameter('accountId', Uuid::fromString($accountId), 'uuid')
            ->orderBy(self::ALIAS.'.'.AssetEntity::FIELD_CREATED_AT, 'DESC')
            ->addOrderBy(self::ALIAS.'.'.AssetEntity::FIELD_ID, 'DESC');

        $this->paginationApplier->applyLimit($qb, $pagination);

        /** @var list<AssetEntity> $page */
        $page = $qb->getQuery()->getResult();

        if ($page === []) {
            return [];
        }

        $ids = array_map(
            static fn (AssetEntity $entity): string => UidUtils::toString($entity->getId()),
            $page,
        );

        return $this->listViewsByIdsInOrder($ids, $accountId);
    }

    /** @return list<AssetEntity> */
    public function listViewByTaskId(string $taskId, string $accountId): array
    {
        /** @var list<AssetEntity> $entities */
        $entities = $this->viewQuery()
            ->innerJoin(
                self::ALIAS.'.'.AssetEntity::FIELD_TASKS,
                self::ALIAS_FILTER_TASK,
                'WITH',
                self::ALIAS_FILTER_TASK.'.'.TaskEntity::FIELD_ID.' = :taskId',
            )
            ->andWhere(self::ALIAS.'.'.AssetEntity::FIELD_ACCOUNT_ID.' = :accountId')
            ->setParameter('taskId', Uuid::fromString($taskId), 'uuid')
            ->setParameter('accountId', Uuid::fromString($accountId), 'uuid')
            ->orderBy(self::ALIAS.'.'.AssetEntity::FIELD_CREATED_AT, 'DESC')
            ->addOrderBy(self::ALIAS.'.'.AssetEntity::FIELD_ID, 'DESC')
            ->getQuery()
            ->getResult();

        return $this->uniqueById($entities);
    }

    private function baseQuery(): QueryBuilder
    {
        return $this->applyNotDeleted(
            $this->unfilteredBaseQuery(),
            self::ALIAS,
            AssetEntity::FIELD_DELETED_AT,
        );
    }

    private function unfilteredBaseQuery(): QueryBuilder
    {
        return $this->entityManager->createQueryBuilder()
            ->select(self::ALIAS)
            ->from(AssetEntity::class, self::ALIAS);
    }

    private function viewQuery(): QueryBuilder
    {
        return $this->baseQuery()
            ->addSelect(self::ALIAS_TASK, self::ALIAS_ASSET_FILE, self::ALIAS_OWNER)
            ->leftJoin(self::ALIAS.'.'.AssetEntity::FIELD_TASKS, self::ALIAS_TASK)
            ->leftJoin(self::ALIAS.'.'.AssetEntity::FIELD_ASSET_FILES, self::ALIAS_ASSET_FILE)
            ->leftJoin(self::ALIAS.'.'.AssetEntity::FIELD_OWNER, self::ALIAS_OWNER);
    }

    /**
     * @param list<string> $ids
     *
     * @return list<AssetEntity>
     */
    private function listViewsByIdsInOrder(array $ids, string $accountId): array
    {
        $qb = $this->viewQuery();
        $orX = $qb->expr()->orX();

        foreach ($ids as $index => $id) {
            $param = 'viewId'.$index;
            $orX->add(self::ALIAS.'.'.AssetEntity::FIELD_ID.' = :'.$param);
            $qb->setParameter($param, Uuid::fromString($id), 'uuid');
        }

        /** @var list<AssetEntity> $entities */
        $entities = $qb
            ->andWhere($orX)
            ->andWhere(self::ALIAS.'.'.AssetEntity::FIELD_ACCOUNT_ID.' = :accountId')
            ->setParameter('accountId', Uuid::fromString($accountId), 'uuid')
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
     * Fetch-joining two collections can duplicate root rows; collapse by identity.
     *
     * @param list<AssetEntity> $entities
     *
     * @return list<AssetEntity>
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
