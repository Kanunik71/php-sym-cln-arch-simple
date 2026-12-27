<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Repository;

use App\Application\Enum\Task\TaskStatusEnum;
use App\Application\Exception\Task\TaskNotFoundException;
use App\Application\Model\Common\PaginationModel;
use App\Application\Model\Task\Read\TaskPageModel;
use App\Application\Model\Task\Read\TaskViewModel;
use App\Application\Model\Task\TaskModel;
use App\Application\Port\Task\TaskLockInterface;
use App\Application\Port\Task\TaskRepositoryInterface;
use App\Infrastructure\Persistence\Doctrine\Entity\TaskEntity;
use App\Infrastructure\Persistence\Doctrine\Entity\TaskUserEntity;
use App\Infrastructure\Persistence\Doctrine\Mapper\TaskMapper;
use App\Infrastructure\Persistence\Doctrine\Query\Task\TaskEntityFetcher;
use App\Infrastructure\Persistence\Doctrine\Utils\DoctrineLockUtils;
use App\Infrastructure\Persistence\Doctrine\Utils\DoctrineUuidUtils;
use App\Shared\Utils\ArrayUtils;
use App\Shared\Utils\UidUtils;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;

final readonly class DoctrineTaskRepository implements TaskRepositoryInterface, TaskLockInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private TaskMapper $taskMapper,
        private TaskEntityFetcher $taskEntityFetcher,
    ) {
    }

    public function save(TaskModel $task, ?array $users = null): TaskModel
    {
        $entity = $this->taskEntityFetcher->findViewById($task->id);

        $entity = $this->taskMapper->toEntity($task, $entity, $users);
        $this->entityManager->persist($entity);

        return $this->taskMapper->toModel($entity);
    }

    public function findById(string $id): ?TaskModel
    {
        $entity = $this->taskEntityFetcher->findById($id);

        return $entity !== null ? $this->taskMapper->toModel($entity) : null;
    }

    public function findView(string $id): ?TaskViewModel
    {
        $entity = $this->taskEntityFetcher->findViewById($id);

        if ($entity === null) {
            return null;
        }

        return $this->taskMapper->toViewModel($entity);
    }

    public function listByIds(array $ids): array
    {
        return $this->taskMapper->toModelArray($this->taskEntityFetcher->listByIds($ids));
    }

    public function lockForUpdateByIds(array $ids): array
    {
        return $this->taskMapper->toModelMap($this->taskEntityFetcher->lockForUpdateByIds($ids));
    }

    public function lockForKeyShareByIds(array $ids): array
    {
        return $this->taskMapper->toModelMap($this->taskEntityFetcher->lockForKeyShareByIds($ids));
    }

    public function listViewPageByUserId(string $userId, PaginationModel $pagination): TaskPageModel
    {
        return new TaskPageModel(
            items: $this->taskMapper->toViewModelArray(
                $this->taskEntityFetcher->listViewPageByUserId($userId, $pagination),
            ),
            total: $this->taskEntityFetcher->countVisibleToUser($userId),
            page: $pagination->page,
            perPage: $pagination->perPage,
        );
    }

    public function listByUserId(string $userId): array
    {
        return $this->taskMapper->toModelArray($this->taskEntityFetcher->listByUserId($userId));
    }

    public function listByOwnerId(string $ownerId): array
    {
        return $this->taskMapper->toModelArray($this->taskEntityFetcher->listByOwnerId($ownerId));
    }

    public function listOwnedTaskIdsBatch(string $ownerId, string $cursor, int $limit): array
    {
        return array_map(
            static fn (TaskEntity $entity): string => UidUtils::toString($entity->getId()),
            $this->taskEntityFetcher->listOwnedBatch($ownerId, $cursor, $limit),
        );
    }

    public function listParticipantTaskIdsBatch(string $userId, string $cursor, int $limit): array
    {
        return array_map(
            static fn (TaskEntity $entity): string => UidUtils::toString($entity->getId()),
            $this->taskEntityFetcher->listParticipantBatch($userId, $cursor, $limit),
        );
    }

    public function listUsers(string $taskId): array
    {
        $entity = $this->taskEntityFetcher->findViewById($taskId);

        if ($entity === null) {
            throw TaskNotFoundException::forResource($taskId);
        }

        return $this->taskMapper->extractUsers($entity);
    }

    public function listUsersByTaskIds(array $taskIds): array
    {
        if ($taskIds === []) {
            return [];
        }

        $usersByTaskId = [];

        foreach ($this->taskEntityFetcher->listViewByIds($taskIds) as $entity) {
            $usersByTaskId[UidUtils::toString($entity->getId())] = $this->taskMapper->extractUsers($entity);
        }

        return $usersByTaskId;
    }

    public function lockUsersForKeyShareByTaskIds(array $taskIds): array
    {
        if ($taskIds === []) {
            return [];
        }

        $taskIds = ArrayUtils::uniquePreservingOrder($taskIds);
        $connection = $this->entityManager->getConnection();
        DoctrineLockUtils::assertTransactionActive($connection);
        $platform = $connection->getDatabasePlatform();
        [$placeholders, $params, $types] = DoctrineUuidUtils::expandInList($taskIds, $platform, 'taskId');

        $sql = strtr(
            'SELECT {id} FROM {table} WHERE {task} IN ({placeholders}) ORDER BY {id} FOR KEY SHARE',
            [
                '{id}' => TaskUserEntity::COLUMN_ID,
                '{table}' => TaskUserEntity::TABLE,
                '{task}' => TaskUserEntity::COLUMN_TASK_ID,
                '{placeholders}' => implode(', ', $placeholders),
            ],
        );

        $connection->fetchFirstColumn($sql, $params, $types);

        return $this->listUsersByTaskIds($taskIds);
    }

    public function listStatusesByIds(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $connection = $this->entityManager->getConnection();
        $platform = $connection->getDatabasePlatform();
        $statuses = [];

        $table = TaskEntity::TABLE;
        $statusCol = TaskEntity::COLUMN_STATUS;
        $idCol = TaskEntity::COLUMN_ID;

        $sql = <<<SQL
            SELECT {$statusCol} FROM {$table} WHERE {$idCol} = :{$idCol}
            SQL;

        foreach ($ids as $id) {
            $statusValue = $connection->fetchOne(
                $sql,
                [$idCol => DoctrineUuidUtils::toDatabaseValue($id, $platform)],
                [$idCol => DoctrineUuidUtils::bindingType()],
            );

            if (!is_string($statusValue)) {
                continue;
            }

            $statuses[$id] = TaskStatusEnum::from($statusValue);
        }

        return $statuses;
    }

    public function delete(TaskModel $task): void
    {
        $entity = $this->taskEntityFetcher->findById($task->id);

        if ($entity === null) {
            return;
        }

        $this->entityManager->remove($entity);
    }

    public function deleteUsersByTaskId(string $taskId): void
    {
        $connection = $this->entityManager->getConnection();
        $platform = $connection->getDatabasePlatform();

        $sql = strtr(
            'DELETE FROM {table} WHERE {task_id} = :taskId',
            [
                '{table}' => TaskUserEntity::TABLE,
                '{task_id}' => TaskUserEntity::COLUMN_TASK_ID,
            ],
        );

        $connection->executeStatement(
            $sql,
            ['taskId' => DoctrineUuidUtils::toDatabaseValue($taskId, $platform)],
            ['taskId' => DoctrineUuidUtils::bindingType()],
        );
    }

    public function clearChildrenParentId(string $taskId): void
    {
        $connection = $this->entityManager->getConnection();
        $platform = $connection->getDatabasePlatform();

        $sql = strtr(
            'UPDATE {table} SET {parent_id} = NULL WHERE {parent_id} = :id',
            [
                '{table}' => TaskEntity::TABLE,
                '{parent_id}' => TaskEntity::COLUMN_PARENT_ID,
            ],
        );

        $connection->executeStatement(
            $sql,
            ['id' => DoctrineUuidUtils::toDatabaseValue($taskId, $platform)],
            ['id' => DoctrineUuidUtils::bindingType()],
        );
    }

    public function deleteOrphanedTaskUsersBatch(int $limit): int
    {
        $connection = $this->entityManager->getConnection();

        $sql = strtr(
            <<<'SQL'
                WITH batch AS (
                    SELECT tu.{id}
                    FROM {task_users} tu
                    WHERE NOT EXISTS (SELECT 1 FROM {tasks} t WHERE t.{task_pk} = tu.{task_id})
                    ORDER BY tu.{id}
                    LIMIT :limit
                    FOR UPDATE SKIP LOCKED
                )
                DELETE FROM {task_users} tu
                USING batch b
                WHERE tu.{id} = b.{id}
                SQL,
            [
                '{task_users}' => TaskUserEntity::TABLE,
                '{id}' => TaskUserEntity::COLUMN_ID,
                '{task_id}' => TaskUserEntity::COLUMN_TASK_ID,
                '{tasks}' => TaskEntity::TABLE,
                '{task_pk}' => TaskEntity::COLUMN_ID,
            ],
        );

        return (int) $connection->executeStatement($sql, ['limit' => $limit], ['limit' => ParameterType::INTEGER]);
    }

    public function clearOrphanedTaskParentsBatch(int $limit): int
    {
        $connection = $this->entityManager->getConnection();

        $sql = strtr(
            <<<'SQL'
                WITH batch AS (
                    SELECT t.{task_id}
                    FROM {tasks} t
                    WHERE t.{parent_id} IS NOT NULL
                      AND NOT EXISTS (SELECT 1 FROM {tasks} p WHERE p.{task_pk} = t.{parent_id})
                    ORDER BY t.{task_id}
                    LIMIT :limit
                    FOR UPDATE SKIP LOCKED
                )
                UPDATE {tasks} t
                SET {parent_id} = NULL
                FROM batch b
                WHERE t.{task_id} = b.{task_id}
                SQL,
            [
                '{tasks}' => TaskEntity::TABLE,
                '{task_id}' => TaskEntity::COLUMN_ID,
                '{task_pk}' => TaskEntity::COLUMN_ID,
                '{parent_id}' => TaskEntity::COLUMN_PARENT_ID,
            ],
        );

        return (int) $connection->executeStatement($sql, ['limit' => $limit], ['limit' => ParameterType::INTEGER]);
    }
}
