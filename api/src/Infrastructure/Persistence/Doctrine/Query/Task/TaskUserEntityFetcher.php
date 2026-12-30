<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Query\Task;

use App\Application\Enum\Task\TaskUserStatusEnum;
use App\Infrastructure\Persistence\Doctrine\Entity\TaskEntity;
use App\Infrastructure\Persistence\Doctrine\Entity\TaskUserEntity;
use App\Infrastructure\Persistence\Doctrine\Utils\DoctrineUuidUtils;
use App\Shared\Utils\ArrayUtils;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Loads active tasks' participant rows by task ids in one query, grouped by
 * task id; an active task without participants maps to an empty list, while
 * missing/soft-deleted/foreign-account tasks are absent. Optional accountId
 * scopes the tasks. Uses a flat SQL projection: read-path never fetch-joins
 * the owned taskUsers collection.
 */
final readonly class TaskUserEntityFetcher
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @param list<string> $taskIds
     *
     * @return array<string, list<TaskUserRow>>
     */
    public function listByTaskIds(array $taskIds, ?string $accountId = null): array
    {
        if ($taskIds === []) {
            return [];
        }

        $taskIds = ArrayUtils::uniquePreservingOrder($taskIds);
        $connection = $this->entityManager->getConnection();
        $platform = $connection->getDatabasePlatform();
        [$placeholders, $params, $types] = DoctrineUuidUtils::expandInList($taskIds, $platform, 'taskId');
        $accountCondition = '';

        if ($accountId !== null) {
            $accountCondition = ' AND t.{account_id} = :taskAccountId';
            $params['taskAccountId'] = DoctrineUuidUtils::toDatabaseValue($accountId, $platform);
            $types['taskAccountId'] = DoctrineUuidUtils::bindingType();
        }

        $sql = strtr(
            'SELECT t.{id} AS {task_id}, tu.{user_id} AS {user_id}, tu.{status} AS {status} '
            .'FROM {tasks} t LEFT JOIN {task_users} tu ON tu.{task_id} = t.{id} '
            .'WHERE t.{id} IN ({placeholders}) AND t.{deleted_at} IS NULL'.$accountCondition.' '
            .'ORDER BY t.{id}, tu.{task_user_id}',
            [
                '{id}' => TaskEntity::COLUMN_ID,
                '{task_user_id}' => TaskUserEntity::COLUMN_ID,
                '{task_id}' => TaskUserEntity::COLUMN_TASK_ID,
                '{user_id}' => TaskUserEntity::COLUMN_USER_ID,
                '{status}' => TaskUserEntity::COLUMN_STATUS,
                '{tasks}' => TaskEntity::TABLE,
                '{task_users}' => TaskUserEntity::TABLE,
                '{deleted_at}' => TaskEntity::COLUMN_DELETED_AT,
                '{account_id}' => TaskEntity::COLUMN_ACCOUNT_ID,
                '{placeholders}' => implode(', ', $placeholders),
            ],
        );

        $rows = $connection->fetchAllAssociative($sql, $params, $types);
        $taskUsersByTaskId = [];

        foreach ($rows as $row) {
            $taskId = DoctrineUuidUtils::binaryToString($row[TaskUserEntity::COLUMN_TASK_ID], $platform);
            $taskUsersByTaskId[$taskId] ??= [];
            $userIdValue = $row[TaskUserEntity::COLUMN_USER_ID];
            $statusValue = $row[TaskUserEntity::COLUMN_STATUS];

            if ($userIdValue === null || !is_string($statusValue)) {
                continue;
            }

            $taskUsersByTaskId[$taskId][] = new TaskUserRow(
                userId: DoctrineUuidUtils::binaryToString($userIdValue, $platform),
                status: TaskUserStatusEnum::from($statusValue),
            );
        }

        return $taskUsersByTaskId;
    }
}
