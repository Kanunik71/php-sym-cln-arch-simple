<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Query\Asset;

use App\Application\Model\Common\PaginationModel;
use App\Infrastructure\Persistence\Doctrine\Entity\AssetEntity;
use App\Infrastructure\Persistence\Doctrine\Entity\TaskEntity;
use App\Infrastructure\Persistence\Doctrine\Query\Common\DoctrinePaginationApplier;
use App\Infrastructure\Persistence\Doctrine\Query\Task\TaskEntityFetcher;
use App\Infrastructure\Persistence\Doctrine\SoftDelete\SoftDeleteQueryTrait;
use App\Infrastructure\Persistence\Doctrine\Utils\DoctrineLockUtils;
use App\Infrastructure\Persistence\Doctrine\Utils\DoctrineUuidUtils;
use App\Shared\Utils\ArrayUtils;
use App\Shared\Utils\UidUtils;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Symfony\Component\Uid\Uuid;

/**
 * Loads AssetEntity roots only; relations (tasks, assetFiles, owner) are
 * batch-loaded by DoctrineRelations buckets, never fetch-joined here.
 * listTasksByAssetIds loads the asset->task relation for those buckets.
 *
 * Soft-deleted assets are hidden from all regular queries.
 */
final readonly class AssetEntityFetcher
{
    use SoftDeleteQueryTrait;

    private const ALIAS = 'a';

    private const ALIAS_FILTER_TASK = 'ft';

    public function __construct(
        private EntityManagerInterface $entityManager,
        private DoctrinePaginationApplier $paginationApplier,
        private TaskEntityFetcher $taskEntityFetcher,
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
     * Page of root entities; relations are batch-loaded by the caller.
     *
     * @return list<AssetEntity>
     */
    public function listPageByOwnerId(string $accountId, string $ownerId, PaginationModel $pagination): array
    {
        $qb = $this->baseQuery()
            ->andWhere(self::ALIAS.'.'.AssetEntity::FIELD_OWNER_ID.' = :ownerId')
            ->andWhere(self::ALIAS.'.'.AssetEntity::FIELD_ACCOUNT_ID.' = :accountId')
            ->setParameter('ownerId', Uuid::fromString($ownerId), 'uuid')
            ->setParameter('accountId', Uuid::fromString($accountId), 'uuid')
            ->orderBy(self::ALIAS.'.'.AssetEntity::FIELD_CREATED_AT, 'DESC')
            ->addOrderBy(self::ALIAS.'.'.AssetEntity::FIELD_ID, 'DESC');

        $this->paginationApplier->applyLimit($qb, $pagination);

        /** @var list<AssetEntity> $entities */
        $entities = $qb->getQuery()->getResult();

        return $entities;
    }

    /**
     * Root assets bound to the task; the join is a scope predicate only.
     *
     * @return list<AssetEntity>
     */
    public function listByTaskId(string $taskId, string $accountId): array
    {
        /** @var list<AssetEntity> $entities */
        $entities = $this->baseQuery()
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

        return $entities;
    }

    /**
     * Loads tasks bound to the assets (link rows + task entities), grouped by
     * asset id; missing, soft-deleted or foreign-account tasks are skipped.
     *
     * @param list<string> $assetIds
     *
     * @return array<string, list<TaskEntity>>
     */
    public function listTasksByAssetIds(array $assetIds, string $accountId): array
    {
        if ($assetIds === []) {
            return [];
        }

        $taskIdsByAssetId = $this->listTaskIdsByAssetIds($assetIds);

        if ($taskIdsByAssetId === []) {
            return [];
        }

        $taskIds = array_merge(...array_values($taskIdsByAssetId));
        $tasksById = ArrayUtils::keyBy(
            $this->taskEntityFetcher->listByIds($taskIds, $accountId),
            static fn (TaskEntity $task): string => UidUtils::toString($task->getId()),
        );

        return array_map(
            static function (array $groupTaskIds) use ($tasksById): array {
                $tasks = [];

                foreach ($groupTaskIds as $taskId) {
                    if (isset($tasksById[$taskId])) {
                        $tasks[] = $tasksById[$taskId];
                    }
                }

                return $tasks;
            },
            $taskIdsByAssetId,
        );
    }

    /**
     * @param list<string> $assetIds
     *
     * @return array<string, list<string>>
     */
    private function listTaskIdsByAssetIds(array $assetIds): array
    {
        $assetIds = ArrayUtils::uniquePreservingOrder($assetIds);
        $connection = $this->entityManager->getConnection();
        $platform = $connection->getDatabasePlatform();
        [$placeholders, $params, $types] = DoctrineUuidUtils::expandInList($assetIds, $platform, 'assetId');

        $sql = strtr(
            'SELECT {asset_id}, {task_id} FROM {table} WHERE {asset_id} IN ({placeholders}) ORDER BY {asset_id}, {task_id}',
            [
                '{asset_id}' => AssetEntity::JOIN_COLUMN_ASSET_ID,
                '{task_id}' => AssetEntity::JOIN_COLUMN_TASK_ID,
                '{table}' => AssetEntity::JOIN_TABLE_TASK,
                '{placeholders}' => implode(', ', $placeholders),
            ],
        );

        $rows = $connection->fetchAllAssociative($sql, $params, $types);
        $taskIdsByAssetId = [];

        foreach ($rows as $row) {
            $assetId = DoctrineUuidUtils::binaryToString($row[AssetEntity::JOIN_COLUMN_ASSET_ID], $platform);
            $taskId = DoctrineUuidUtils::binaryToString($row[AssetEntity::JOIN_COLUMN_TASK_ID], $platform);
            $taskIdsByAssetId[$assetId][] = $taskId;
        }

        return $taskIdsByAssetId;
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
}
