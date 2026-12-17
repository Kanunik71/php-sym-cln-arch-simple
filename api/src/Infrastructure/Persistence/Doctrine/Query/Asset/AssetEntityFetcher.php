<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Query\Asset;

use App\Application\Model\Common\PaginationModel;
use App\Infrastructure\Persistence\Doctrine\Entity\AssetEntity;
use App\Infrastructure\Persistence\Doctrine\Entity\TaskEntity;
use App\Infrastructure\Persistence\Doctrine\Query\Common\DoctrinePaginationApplier;
use App\Infrastructure\Persistence\Doctrine\Utils\DoctrineLockUtils;
use App\Shared\Utils\UidUtils;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use InvalidArgumentException;
use Symfony\Component\Uid\Uuid;

/**
 * Loads AssetEntity with the associations the caller needs (no lazy follow-up for Mapper).
 *
 * - Light (`findById` / `listByOwnerId`): root only — ownerId is a scalar column.
 * - View (`findViewById` / `listViewPageByOwnerId` / `listViewByTaskId`): tasks + assetFiles.
 * - Detail (`findDetailById`): same as view (task.parentId is scalar on Task).
 */
final readonly class AssetEntityFetcher
{
    private const ALIAS = 'a';

    private const ALIAS_TASK = 't';

    private const ALIAS_ASSET_FILE = 'af';

    private const ALIAS_FILTER_TASK = 'ft';

    public function __construct(
        private EntityManagerInterface $entityManager,
        private DoctrinePaginationApplier $paginationApplier,
    ) {
    }

    public function findById(string $id): ?AssetEntity
    {
        /** @var AssetEntity|null $entity */
        $entity = $this->baseQuery()
            ->where(self::ALIAS.'.'.AssetEntity::FIELD_ID.' = :id')
            ->setParameter('id', Uuid::fromString($id), 'uuid')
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

        $ids = array_values(array_unique($ids));
        $qb = $this->baseQuery();
        $orX = $qb->expr()->orX();

        foreach ($ids as $index => $id) {
            $param = 'listId'.$index;
            $orX->add(self::ALIAS.'.'.AssetEntity::FIELD_ID.' = :'.$param);
            $qb->setParameter($param, Uuid::fromString($id), 'uuid');
        }

        /** @var list<AssetEntity> $entities */
        $entities = $qb
            ->where($orX)
            ->getQuery()
            ->getResult();

        return $entities;
    }

    public function findViewById(string $id): ?AssetEntity
    {
        /** @var list<AssetEntity> $entities */
        $entities = $this->viewQuery()
            ->where(self::ALIAS.'.'.AssetEntity::FIELD_ID.' = :id')
            ->setParameter('id', Uuid::fromString($id), 'uuid')
            ->getQuery()
            ->getResult();

        $unique = $this->uniqueById($entities);

        return $unique[0] ?? null;
    }

    public function findDetailById(string $id): ?AssetEntity
    {
        return $this->findViewById($id);
    }

    /** @return list<AssetEntity> */
    public function listByOwnerId(string $ownerId): array
    {
        /** @var list<AssetEntity> $entities */
        $entities = $this->baseQuery()
            ->where(self::ALIAS.'.'.AssetEntity::FIELD_OWNER_ID.' = :ownerId')
            ->setParameter('ownerId', Uuid::fromString($ownerId), 'uuid')
            ->orderBy(self::ALIAS.'.'.AssetEntity::FIELD_CREATED_AT, 'DESC')
            ->addOrderBy(self::ALIAS.'.'.AssetEntity::FIELD_ID, 'DESC')
            ->getQuery()
            ->getResult();

        return $entities;
    }

    /**
     * Keyset batch of assets owned by the user, ordered by id ascending.
     *
     * @return list<AssetEntity>
     */
    public function listByOwnerIdBatch(string $ownerId, string $cursor, int $limit): array
    {
        if ($limit < 1) {
            throw new InvalidArgumentException('Limit must be at least 1.');
        }

        /** @var list<AssetEntity> $entities */
        $entities = $this->baseQuery()
            ->where(self::ALIAS.'.'.AssetEntity::FIELD_OWNER_ID.' = :ownerId')
            ->andWhere(self::ALIAS.'.'.AssetEntity::FIELD_ID.' > :cursor')
            ->setParameter('ownerId', Uuid::fromString($ownerId), 'uuid')
            ->setParameter('cursor', Uuid::fromString($cursor), 'uuid')
            ->orderBy(self::ALIAS.'.'.AssetEntity::FIELD_ID, 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return $entities;
    }

    public function countByOwnerId(string $ownerId): int
    {
        $count = $this->entityManager->createQueryBuilder()
            ->select('COUNT('.self::ALIAS.'.'.AssetEntity::FIELD_ID.')')
            ->from(AssetEntity::class, self::ALIAS)
            ->where(self::ALIAS.'.'.AssetEntity::FIELD_OWNER_ID.' = :ownerId')
            ->setParameter('ownerId', Uuid::fromString($ownerId), 'uuid')
            ->getQuery()
            ->getSingleScalarResult();

        return (int) $count;
    }

    /**
     * Page of view entities. Limit applies to assets, not joined task/file rows.
     *
     * @return list<AssetEntity>
     */
    public function listViewPageByOwnerId(string $ownerId, PaginationModel $pagination): array
    {
        $qb = $this->baseQuery()
            ->where(self::ALIAS.'.'.AssetEntity::FIELD_OWNER_ID.' = :ownerId')
            ->setParameter('ownerId', Uuid::fromString($ownerId), 'uuid')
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

        return $this->listViewsByIdsInOrder($ids);
    }

    /** @return list<AssetEntity> */
    public function listViewByTaskId(string $taskId): array
    {
        /** @var list<AssetEntity> $entities */
        $entities = $this->viewQuery()
            ->innerJoin(
                self::ALIAS.'.'.AssetEntity::FIELD_TASKS,
                self::ALIAS_FILTER_TASK,
                'WITH',
                self::ALIAS_FILTER_TASK.'.'.TaskEntity::FIELD_ID.' = :taskId',
            )
            ->setParameter('taskId', Uuid::fromString($taskId), 'uuid')
            ->orderBy(self::ALIAS.'.'.AssetEntity::FIELD_CREATED_AT, 'DESC')
            ->addOrderBy(self::ALIAS.'.'.AssetEntity::FIELD_ID, 'DESC')
            ->getQuery()
            ->getResult();

        return $this->uniqueById($entities);
    }

    private function baseQuery(): QueryBuilder
    {
        return $this->entityManager->createQueryBuilder()
            ->select(self::ALIAS)
            ->from(AssetEntity::class, self::ALIAS);
    }

    private function viewQuery(): QueryBuilder
    {
        return $this->baseQuery()
            ->addSelect(self::ALIAS_TASK, self::ALIAS_ASSET_FILE)
            ->leftJoin(self::ALIAS.'.'.AssetEntity::FIELD_TASKS, self::ALIAS_TASK)
            ->leftJoin(self::ALIAS.'.'.AssetEntity::FIELD_ASSET_FILES, self::ALIAS_ASSET_FILE);
    }

    /**
     * @param list<string> $ids
     *
     * @return list<AssetEntity>
     */
    private function listViewsByIdsInOrder(array $ids): array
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
            ->where($orX)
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
