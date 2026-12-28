<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Repository;

use App\Application\Enum\Task\TaskStatusEnum;
use App\Application\Model\TaskGroup\Read\TaskStatusCountsModel;
use App\Application\Model\TaskGroup\TaskGroupMembershipFactsModel;
use App\Application\Model\TaskGroup\TaskGroupModel;
use App\Application\Port\TaskGroup\TaskGroupLockInterface;
use App\Application\Port\TaskGroup\TaskGroupRepositoryInterface;
use App\Infrastructure\Persistence\Doctrine\Entity\TaskEntity;
use App\Infrastructure\Persistence\Doctrine\Entity\TaskGroupEntity;
use App\Infrastructure\Persistence\Doctrine\Mapper\TaskGroupMapper;
use App\Infrastructure\Persistence\Doctrine\Query\TaskGroup\TaskGroupEntityFetcher;
use App\Infrastructure\Persistence\Doctrine\Utils\DoctrineUuidUtils;
use App\Shared\Utils\ArrayUtils;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;

final readonly class DoctrineTaskGroupRepository implements TaskGroupRepositoryInterface, TaskGroupLockInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private TaskGroupMapper $taskGroupMapper,
        private TaskGroupEntityFetcher $taskGroupEntityFetcher,
    ) {
    }

    public function save(TaskGroupModel $taskGroup): TaskGroupModel
    {
        $entity = $this->taskGroupEntityFetcher->findById($taskGroup->id, $taskGroup->accountId);

        $entity = $this->taskGroupMapper->toEntity($taskGroup, $entity);
        $this->entityManager->persist($entity);

        return $this->taskGroupMapper->toModel($entity);
    }

    public function findById(string $id, string $accountId): ?TaskGroupModel
    {
        $entity = $this->taskGroupEntityFetcher->findById($id, $accountId);

        return $entity !== null ? $this->taskGroupMapper->toModel($entity) : null;
    }

    public function listBatchBefore(string $beforeId, string $accountId, int $limit): array
    {
        return $this->taskGroupMapper->toModelArray(
            $this->taskGroupEntityFetcher->listBatchBefore($beforeId, $accountId, $limit),
        );
    }

    public function listTaskStatusCountsByIds(array $taskGroupIds, string $accountId): array
    {
        if ($taskGroupIds === []) {
            return [];
        }

        $connection = $this->entityManager->getConnection();
        $platform = $connection->getDatabasePlatform();
        $joinTable = TaskGroupEntity::JOIN_TABLE_TASK;
        $groupCol = TaskGroupEntity::JOIN_COLUMN_TASK_GROUP_ID;
        $taskCol = TaskGroupEntity::JOIN_COLUMN_TASK_ID;
        $groupsTable = TaskGroupEntity::TABLE;
        $groupsIdCol = TaskGroupEntity::COLUMN_ID;
        $groupsAccountCol = TaskGroupEntity::COLUMN_ACCOUNT_ID;
        $groupsDeletedCol = TaskGroupEntity::COLUMN_DELETED_AT;
        $tasksTable = TaskEntity::TABLE;
        $statusCol = TaskEntity::COLUMN_STATUS;
        $idCol = TaskEntity::COLUMN_ID;
        $tasksAccountCol = TaskEntity::COLUMN_ACCOUNT_ID;
        $tasksDeletedCol = TaskEntity::COLUMN_DELETED_AT;
        [$placeholders, $params, $types] = DoctrineUuidUtils::expandInList($taskGroupIds, $platform, $groupCol);
        $params['groupAccountId'] = DoctrineUuidUtils::toDatabaseValue($accountId, $platform);
        $types['groupAccountId'] = DoctrineUuidUtils::bindingType();
        $params['taskAccountId'] = DoctrineUuidUtils::toDatabaseValue($accountId, $platform);
        $types['taskAccountId'] = DoctrineUuidUtils::bindingType();
        $inList = implode(', ', $placeholders);

        $sql = <<<SQL
            SELECT tgt.{$groupCol} AS {$groupCol},
                   t.{$statusCol} AS {$statusCol},
                   COUNT(t.{$idCol}) AS task_count
            FROM {$joinTable} tgt
            INNER JOIN {$groupsTable} g ON g.{$groupsIdCol} = tgt.{$groupCol}
            INNER JOIN {$tasksTable} t ON t.{$idCol} = tgt.{$taskCol}
            WHERE tgt.{$groupCol} IN ({$inList})
              AND g.{$groupsAccountCol} = :groupAccountId
              AND g.{$groupsDeletedCol} IS NULL
              AND t.{$tasksAccountCol} = :taskAccountId
              AND t.{$tasksDeletedCol} IS NULL
            GROUP BY tgt.{$groupCol}, t.{$statusCol}
            SQL;

        /** @var list<array{task_group_id: mixed, status: string, task_count: int|string}> $rows */
        $rows = $connection->fetchAllAssociative($sql, $params, $types);

        $countsById = [];

        foreach ($taskGroupIds as $taskGroupId) {
            $countsById[$taskGroupId] = TaskStatusCountsModel::empty();
        }

        foreach ($rows as $row) {
            $groupId = DoctrineUuidUtils::binaryToString($row[$groupCol], $platform);
            $status = TaskStatusEnum::from($row[$statusCol]);
            $countsById[$groupId] = $countsById[$groupId]->withCount($status, (int) $row['task_count']);
        }

        return $countsById;
    }

    public function listByTaskId(string $taskId, string $accountId): array
    {
        $connection = $this->entityManager->getConnection();
        $platform = $connection->getDatabasePlatform();

        $joinTable = TaskGroupEntity::JOIN_TABLE_TASK;
        $groupCol = TaskGroupEntity::JOIN_COLUMN_TASK_GROUP_ID;
        $taskCol = TaskGroupEntity::JOIN_COLUMN_TASK_ID;

        $sql = <<<SQL
            SELECT {$groupCol} FROM {$joinTable} WHERE {$taskCol} = :{$taskCol}
            SQL;

        /** @var list<string> $binaryGroupIds */
        $binaryGroupIds = $connection->fetchFirstColumn(
            $sql,
            [$taskCol => DoctrineUuidUtils::toDatabaseValue($taskId, $platform)],
            [$taskCol => DoctrineUuidUtils::bindingType()],
        );

        if ($binaryGroupIds === []) {
            return [];
        }

        $groupIds = DoctrineUuidUtils::binaryToStringArray($binaryGroupIds, $platform);

        $groups = $this->listByIds($groupIds, $accountId);

        usort(
            $groups,
            static fn (TaskGroupModel $left, TaskGroupModel $right): int => $right->createdAt <=> $left->createdAt,
        );

        return $groups;
    }

    public function listByIds(array $ids, string $accountId): array
    {
        return $this->taskGroupMapper->toModelArray($this->taskGroupEntityFetcher->listByIds($ids, $accountId));
    }

    public function lockForUpdateByIds(array $ids, string $accountId): array
    {
        return $this->taskGroupMapper->toModelMap(
            $this->taskGroupEntityFetcher->lockForUpdateByIds($ids, $accountId),
        );
    }

    public function lockForKeyShareByIds(array $ids, string $accountId): array
    {
        return $this->taskGroupMapper->toModelMap(
            $this->taskGroupEntityFetcher->lockForKeyShareByIds($ids, $accountId),
        );
    }

    public function listMembershipFactsByIds(array $taskGroupIds, string $accountId): array
    {
        if ($taskGroupIds === []) {
            return [];
        }

        $connection = $this->entityManager->getConnection();
        $platform = $connection->getDatabasePlatform();

        $nonTerminalStatuses = TaskStatusEnum::thatKeepAssetInProgress();

        $joinTable = TaskGroupEntity::JOIN_TABLE_TASK;
        $groupCol = TaskGroupEntity::JOIN_COLUMN_TASK_GROUP_ID;
        $taskCol = TaskGroupEntity::JOIN_COLUMN_TASK_ID;
        $groupsTable = TaskGroupEntity::TABLE;
        $groupsIdCol = TaskGroupEntity::COLUMN_ID;
        $groupsAccountCol = TaskGroupEntity::COLUMN_ACCOUNT_ID;
        $groupsDeletedCol = TaskGroupEntity::COLUMN_DELETED_AT;
        $tasksTable = TaskEntity::TABLE;
        $statusCol = TaskEntity::COLUMN_STATUS;
        $idCol = TaskEntity::COLUMN_ID;
        $tasksAccountCol = TaskEntity::COLUMN_ACCOUNT_ID;
        $tasksDeletedCol = TaskEntity::COLUMN_DELETED_AT;
        [$placeholders, $params, $types] = DoctrineUuidUtils::expandInList($taskGroupIds, $platform, $groupCol);
        $params['groupAccountId'] = DoctrineUuidUtils::toDatabaseValue($accountId, $platform);
        $types['groupAccountId'] = DoctrineUuidUtils::bindingType();
        $params['taskAccountId'] = DoctrineUuidUtils::toDatabaseValue($accountId, $platform);
        $types['taskAccountId'] = DoctrineUuidUtils::bindingType();

        $statusPlaceholders = [];
        foreach ($nonTerminalStatuses as $index => $status) {
            $key = $statusCol.$index;
            $statusPlaceholders[] = ':'.$key;
            $params[$key] = $status->value;
        }

        $statusInList = implode(', ', $statusPlaceholders);
        $inList = implode(', ', $placeholders);

        $sql = <<<SQL
            SELECT tgt.{$groupCol} AS {$groupCol},
                   COUNT(t.{$idCol}) AS task_count,
                   COALESCE(SUM(CASE WHEN t.{$statusCol} IN ({$statusInList}) THEN 1 ELSE 0 END), 0) AS has_non_terminal
            FROM {$joinTable} tgt
            INNER JOIN {$groupsTable} g ON g.{$groupsIdCol} = tgt.{$groupCol}
            INNER JOIN {$tasksTable} t ON t.{$idCol} = tgt.{$taskCol}
            WHERE tgt.{$groupCol} IN ({$inList})
              AND g.{$groupsAccountCol} = :groupAccountId
              AND g.{$groupsDeletedCol} IS NULL
              AND t.{$tasksAccountCol} = :taskAccountId
              AND t.{$tasksDeletedCol} IS NULL
            GROUP BY tgt.{$groupCol}
            SQL;

        /** @var list<array{task_group_id: mixed, task_count: int|string, has_non_terminal: int|string}> $rows */
        $rows = $connection->fetchAllAssociative($sql, $params, $types);

        $factsById = [];

        foreach ($taskGroupIds as $taskGroupId) {
            $factsById[$taskGroupId] = new TaskGroupMembershipFactsModel(taskCount: 0, hasNonTerminalTask: false);
        }

        foreach ($rows as $row) {
            $groupId = DoctrineUuidUtils::binaryToString($row[$groupCol], $platform);
            $factsById[$groupId] = new TaskGroupMembershipFactsModel(
                taskCount: (int) $row['task_count'],
                hasNonTerminalTask: (int) $row['has_non_terminal'] > 0,
            );
        }

        return $factsById;
    }

    public function delete(TaskGroupModel $taskGroup): void
    {
        $entity = $this->taskGroupEntityFetcher->findById($taskGroup->id, $taskGroup->accountId);

        if ($entity === null) {
            return;
        }

        $entity->markDeleted(new DateTimeImmutable());
        $this->entityManager->persist($entity);
    }

    public function listAccountIdsByGroupIds(array $taskGroupIds): array
    {
        if ($taskGroupIds === []) {
            return [];
        }

        $taskGroupIds = ArrayUtils::uniquePreservingOrder($taskGroupIds);
        $connection = $this->entityManager->getConnection();
        $platform = $connection->getDatabasePlatform();
        [$placeholders, $params, $types] = DoctrineUuidUtils::expandInList($taskGroupIds, $platform, 'groupId');

        $sql = strtr(
            'SELECT {id}, {account_id} FROM {task_groups} WHERE {id} IN ({placeholders}) AND {deleted_at} IS NULL',
            [
                '{id}' => TaskGroupEntity::COLUMN_ID,
                '{account_id}' => TaskGroupEntity::COLUMN_ACCOUNT_ID,
                '{deleted_at}' => TaskGroupEntity::COLUMN_DELETED_AT,
                '{task_groups}' => TaskGroupEntity::TABLE,
                '{placeholders}' => implode(', ', $placeholders),
            ],
        );

        /** @var list<array{id: mixed, account_id: mixed}> $rows */
        $rows = $connection->fetchAllAssociative($sql, $params, $types);
        $result = [];

        foreach ($rows as $row) {
            $result[DoctrineUuidUtils::binaryToString($row[TaskGroupEntity::COLUMN_ID], $platform)] = DoctrineUuidUtils::binaryToString(
                $row[TaskGroupEntity::COLUMN_ACCOUNT_ID],
                $platform,
            );
        }

        return $result;
    }
}
