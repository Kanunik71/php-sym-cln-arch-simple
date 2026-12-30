<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Repository;

use App\Application\Enum\Task\TaskStatusEnum;
use App\Application\Model\Common\PaginationModel;
use App\Application\Model\Task\Read\TaskPageModel;
use App\Application\Model\Task\Read\TaskViewModel;
use App\Application\Model\Task\TaskModel;
use App\Application\Port\Task\TaskLockInterface;
use App\Application\Port\Task\TaskRepositoryInterface;
use App\Infrastructure\Persistence\Doctrine\Entity\TaskEntity;
use App\Infrastructure\Persistence\Doctrine\Entity\TaskUserEntity;
use App\Infrastructure\Persistence\Doctrine\Entity\UserEntity;
use App\Infrastructure\Persistence\Doctrine\Mapper\TaskMapper;
use App\Infrastructure\Persistence\Doctrine\Query\Task\TaskEntityFetcher;
use App\Infrastructure\Persistence\Doctrine\Relations\Task\TaskRelationsLoader;
use App\Infrastructure\Persistence\Doctrine\Utils\DoctrineLockUtils;
use App\Infrastructure\Persistence\Doctrine\Utils\DoctrineUuidUtils;
use App\Shared\Utils\ArrayUtils;
use DateTimeImmutable;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;

final readonly class DoctrineTaskRepository implements TaskRepositoryInterface, TaskLockInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private TaskMapper $taskMapper,
        private TaskEntityFetcher $taskEntityFetcher,
        private TaskRelationsLoader $taskRelationsLoader,
    ) {
    }

    public function save(TaskModel $task, ?array $users = null): TaskModel
    {
        $entity = $this->taskEntityFetcher->findForWriteById($task->id, $task->accountId);

        $entity = $this->taskMapper->toEntity($task, $entity, $users);
        $this->entityManager->persist($entity);

        return $this->taskMapper->toModel($entity);
    }

    public function findById(string $id, string $accountId): ?TaskModel
    {
        $entity = $this->taskEntityFetcher->findById($id, $accountId);

        return $entity !== null ? $this->taskMapper->toModel($entity) : null;
    }

    public function findView(string $id, string $accountId): ?TaskViewModel
    {
        $entity = $this->taskEntityFetcher->findById($id, $accountId);

        if ($entity === null) {
            return null;
        }

        $relations = $this->taskRelationsLoader->prepareView([$entity], $accountId);
        $relations->load();

        return $this->taskMapper->toViewModel($entity, $relations);
    }

    public function listByIds(array $ids, string $accountId): array
    {
        return $this->taskMapper->toModelArray($this->taskEntityFetcher->listByIds($ids, $accountId));
    }

    public function lockForUpdateByIds(array $ids, string $accountId): array
    {
        return $this->taskMapper->toModelMap($this->taskEntityFetcher->lockForUpdateByIds($ids, $accountId));
    }

    public function lockForKeyShareByIds(array $ids, string $accountId): array
    {
        return $this->taskMapper->toModelMap($this->taskEntityFetcher->lockForKeyShareByIds($ids, $accountId));
    }

    public function listViewPageByUserId(string $accountId, string $userId, PaginationModel $pagination): TaskPageModel
    {
        $entities = $this->taskEntityFetcher->listPageByUserId($accountId, $userId, $pagination);
        $relations = $this->taskRelationsLoader->prepareView($entities, $accountId);
        $relations->load();

        return new TaskPageModel(
            items: $this->taskMapper->toViewModelArray($entities, $relations),
            total: $this->taskEntityFetcher->countVisibleToUser($accountId, $userId),
            page: $pagination->page,
            perPage: $pagination->perPage,
        );
    }

    public function listUsers(string $taskId): array
    {
        $relations = $this->taskRelationsLoader->prepareUsers([$taskId]);
        $relations->load();

        return $this->taskMapper->extractUsers($relations->taskUsers->get($taskId));
    }

    public function listUsersByTaskIds(array $taskIds): array
    {
        if ($taskIds === []) {
            return [];
        }

        $relations = $this->taskRelationsLoader->prepareUsers($taskIds);
        $relations->load();

        return array_map(
            fn (array $taskUsers): array => $this->taskMapper->extractUsers($taskUsers),
            $relations->taskUsers->all(),
        );
    }

    public function lockUsersForKeyShareByTaskIds(array $taskIds, string $accountId): array
    {
        if ($taskIds === []) {
            return [];
        }

        $taskIds = ArrayUtils::uniquePreservingOrder($taskIds);
        $connection = $this->entityManager->getConnection();
        DoctrineLockUtils::assertTransactionActive($connection);
        $platform = $connection->getDatabasePlatform();
        [$placeholders, $params, $types] = DoctrineUuidUtils::expandInList($taskIds, $platform, 'taskId');
        $params['lockAccountId'] = DoctrineUuidUtils::toDatabaseValue($accountId, $platform);
        $types['lockAccountId'] = DoctrineUuidUtils::bindingType();

        $sql = strtr(
            'SELECT tu.{user_id} FROM {task_users} tu INNER JOIN {tasks} t ON t.{task_pk} = tu.{task_id} WHERE tu.{task_id} IN ({placeholders}) AND t.{account_id} = :lockAccountId AND t.{deleted_at} IS NULL ORDER BY tu.{id} FOR KEY SHARE OF tu',
            [
                '{task_users}' => TaskUserEntity::TABLE,
                '{tasks}' => TaskEntity::TABLE,
                '{task_pk}' => TaskEntity::COLUMN_ID,
                '{task_id}' => TaskUserEntity::COLUMN_TASK_ID,
                '{user_id}' => TaskUserEntity::COLUMN_USER_ID,
                '{id}' => TaskUserEntity::COLUMN_ID,
                '{account_id}' => TaskEntity::COLUMN_ACCOUNT_ID,
                '{deleted_at}' => TaskEntity::COLUMN_DELETED_AT,
                '{placeholders}' => implode(', ', $placeholders),
            ],
        );

        $connection->fetchFirstColumn($sql, $params, $types);

        $relations = $this->taskRelationsLoader->prepareUsers($taskIds, $accountId);
        $relations->load();

        return array_map(
            fn (array $taskUsers): array => $this->taskMapper->extractUsers($taskUsers),
            $relations->taskUsers->all($accountId),
        );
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
        $deletedCol = TaskEntity::COLUMN_DELETED_AT;

        $sql = <<<SQL
            SELECT {$statusCol} FROM {$table} WHERE {$idCol} = :{$idCol} AND {$deletedCol} IS NULL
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
        $entity = $this->taskEntityFetcher->findById($task->id, $task->accountId);

        if ($entity === null) {
            return;
        }

        $entity->markDeleted(new DateTimeImmutable());
        $this->entityManager->persist($entity);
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

    public function deleteUsersByUserId(string $userId): void
    {
        $connection = $this->entityManager->getConnection();
        $platform = $connection->getDatabasePlatform();

        $sql = strtr(
            'DELETE FROM {table} WHERE {user_id} = :userId',
            [
                '{table}' => TaskUserEntity::TABLE,
                '{user_id}' => TaskUserEntity::COLUMN_USER_ID,
            ],
        );

        $connection->executeStatement(
            $sql,
            ['userId' => DoctrineUuidUtils::toDatabaseValue($userId, $platform)],
            ['userId' => DoctrineUuidUtils::bindingType()],
        );
    }

    public function deleteUsersByUserIdAndAccountId(string $userId, string $accountId): void
    {
        $connection = $this->entityManager->getConnection();
        $platform = $connection->getDatabasePlatform();

        $sql = strtr(
            'DELETE FROM {task_users} tu USING {tasks} t WHERE tu.{user_id} = :userId AND tu.{task_id} = t.{task_pk} AND t.{account_id} = :accountId',
            [
                '{task_users}' => TaskUserEntity::TABLE,
                '{tasks}' => TaskEntity::TABLE,
                '{user_id}' => TaskUserEntity::COLUMN_USER_ID,
                '{task_id}' => TaskUserEntity::COLUMN_TASK_ID,
                '{task_pk}' => TaskEntity::COLUMN_ID,
                '{account_id}' => TaskEntity::COLUMN_ACCOUNT_ID,
            ],
        );

        $connection->executeStatement(
            $sql,
            [
                'userId' => DoctrineUuidUtils::toDatabaseValue($userId, $platform),
                'accountId' => DoctrineUuidUtils::toDatabaseValue($accountId, $platform),
            ],
            [
                'userId' => DoctrineUuidUtils::bindingType(),
                'accountId' => DoctrineUuidUtils::bindingType(),
            ],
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
                    WHERE NOT EXISTS (
                              SELECT 1 FROM {tasks} t
                              WHERE t.{task_pk} = tu.{task_id}
                                AND t.{task_deleted_at} IS NULL
                          )
                       OR NOT EXISTS (
                              SELECT 1 FROM {users} u
                              WHERE u.{user_pk} = tu.{user_id}
                                AND u.{user_deleted_at} IS NULL
                          )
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
                '{user_id}' => TaskUserEntity::COLUMN_USER_ID,
                '{tasks}' => TaskEntity::TABLE,
                '{task_pk}' => TaskEntity::COLUMN_ID,
                '{task_deleted_at}' => TaskEntity::COLUMN_DELETED_AT,
                '{users}' => UserEntity::TABLE,
                '{user_pk}' => UserEntity::COLUMN_ID,
                '{user_deleted_at}' => UserEntity::COLUMN_DELETED_AT,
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
                      AND NOT EXISTS (
                              SELECT 1 FROM {tasks} p
                              WHERE p.{task_pk} = t.{parent_id}
                                AND p.{deleted_at} IS NULL
                          )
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
                '{deleted_at}' => TaskEntity::COLUMN_DELETED_AT,
            ],
        );

        return (int) $connection->executeStatement($sql, ['limit' => $limit], ['limit' => ParameterType::INTEGER]);
    }
}
