<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Link;

use App\Application\Port\TaskGroup\TaskGroupTaskLinkInterface;
use App\Infrastructure\Persistence\Doctrine\DoctrineIdentityMap;
use App\Infrastructure\Persistence\Doctrine\Entity\TaskEntity;
use App\Infrastructure\Persistence\Doctrine\Entity\TaskGroupEntity;
use App\Infrastructure\Persistence\Doctrine\EntityReferenceAdapter;
use App\Infrastructure\Persistence\Doctrine\Utils\DoctrineUuidUtils;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;
use Symfony\Component\Uid\Uuid;

final readonly class DoctrineTaskGroupTaskLink implements TaskGroupTaskLinkInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private EntityReferenceAdapter $entityReference,
        private DoctrineIdentityMap $identityMap,
    ) {
    }

    public function replace(string $taskGroupId, array $taskIds): void
    {
        $taskGroup = $this->entityManager->find(TaskGroupEntity::class, Uuid::fromString($taskGroupId));

        if ($taskGroup === null) {
            throw new LogicException(sprintf('Task group "%s" not found for link replacement.', $taskGroupId));
        }

        $taskGroup->getTasks()->clear();

        foreach ($taskIds as $taskId) {
            $taskGroup->getTasks()->add(
                $this->entityReference->getReference(TaskEntity::class, Uuid::fromString($taskId)),
            );
        }
    }

    public function attach(string $taskGroupId, string $taskId): void
    {
        $sql = strtr(
            <<<'SQL'
                INSERT INTO {table} ({group}, {task})
                VALUES (:group, :task) ON CONFLICT DO NOTHING
                SQL,
            [
                '{table}' => TaskGroupEntity::JOIN_TABLE_TASK,
                '{group}' => TaskGroupEntity::JOIN_COLUMN_TASK_GROUP_ID,
                '{task}' => TaskGroupEntity::JOIN_COLUMN_TASK_ID,
            ],
        );

        $this->entityManager->getConnection()->executeStatement(
            $sql,
            ['group' => $taskGroupId, 'task' => $taskId],
        );

        $this->identityMap->forget(TaskGroupEntity::class, $taskGroupId);
    }

    public function detach(string $taskGroupId, string $taskId): void
    {
        $sql = strtr(
            <<<'SQL'
                DELETE FROM {table} WHERE {group} = :group AND {task} = :task
                SQL,
            [
                '{table}' => TaskGroupEntity::JOIN_TABLE_TASK,
                '{group}' => TaskGroupEntity::JOIN_COLUMN_TASK_GROUP_ID,
                '{task}' => TaskGroupEntity::JOIN_COLUMN_TASK_ID,
            ],
        );

        $this->entityManager->getConnection()->executeStatement(
            $sql,
            ['group' => $taskGroupId, 'task' => $taskId],
        );

        $this->identityMap->forget(TaskGroupEntity::class, $taskGroupId);
    }

    public function contains(string $taskGroupId, string $taskId): bool
    {
        $connection = $this->entityManager->getConnection();
        $platform = $connection->getDatabasePlatform();

        $sql = strtr(
            <<<'SQL'
                SELECT 1 FROM {table} WHERE {group} = :group AND {task} = :task LIMIT 1
                SQL,
            [
                '{table}' => TaskGroupEntity::JOIN_TABLE_TASK,
                '{group}' => TaskGroupEntity::JOIN_COLUMN_TASK_GROUP_ID,
                '{task}' => TaskGroupEntity::JOIN_COLUMN_TASK_ID,
            ],
        );

        $exists = $connection->fetchOne(
            $sql,
            [
                'group' => DoctrineUuidUtils::toDatabaseValue($taskGroupId, $platform),
                'task' => DoctrineUuidUtils::toDatabaseValue($taskId, $platform),
            ],
            [
                'group' => DoctrineUuidUtils::bindingType(),
                'task' => DoctrineUuidUtils::bindingType(),
            ],
        );

        return $exists !== false && $exists !== null;
    }

    public function detachByGroupId(string $taskGroupId): void
    {
        $connection = $this->entityManager->getConnection();
        $platform = $connection->getDatabasePlatform();

        $sql = strtr(
            'DELETE FROM {table} WHERE {group} = :group',
            [
                '{table}' => TaskGroupEntity::JOIN_TABLE_TASK,
                '{group}' => TaskGroupEntity::JOIN_COLUMN_TASK_GROUP_ID,
            ],
        );

        $connection->executeStatement(
            $sql,
            ['group' => DoctrineUuidUtils::toDatabaseValue($taskGroupId, $platform)],
            ['group' => DoctrineUuidUtils::bindingType()],
        );
    }

    public function deleteOrphanedBatch(int $limit): array
    {
        $connection = $this->entityManager->getConnection();
        $platform = $connection->getDatabasePlatform();

        $sql = strtr(
            <<<'SQL'
                WITH batch AS (
                    SELECT tgt.{group_id}, tgt.{task_id}
                    FROM {task_group_task} tgt
                    WHERE NOT EXISTS (
                              SELECT 1 FROM {task_groups} g
                              WHERE g.{group_pk} = tgt.{group_id}
                                AND g.{deleted_at} IS NULL
                          )
                       OR NOT EXISTS (
                              SELECT 1 FROM {tasks} t
                              WHERE t.{task_pk} = tgt.{task_id}
                                AND t.{deleted_at} IS NULL
                          )
                    ORDER BY tgt.{group_id}, tgt.{task_id}
                    LIMIT :limit
                    FOR UPDATE SKIP LOCKED
                )
                DELETE FROM {task_group_task} tgt
                USING batch b
                WHERE tgt.{group_id} = b.{group_id}
                  AND tgt.{task_id} = b.{task_id}
                RETURNING tgt.{group_id}
                SQL,
            [
                '{task_group_task}' => TaskGroupEntity::JOIN_TABLE_TASK,
                '{group_id}' => TaskGroupEntity::JOIN_COLUMN_TASK_GROUP_ID,
                '{task_id}' => TaskGroupEntity::JOIN_COLUMN_TASK_ID,
                '{task_groups}' => TaskGroupEntity::TABLE,
                '{group_pk}' => TaskGroupEntity::COLUMN_ID,
                '{deleted_at}' => TaskGroupEntity::COLUMN_DELETED_AT,
                '{tasks}' => TaskEntity::TABLE,
                '{task_pk}' => TaskEntity::COLUMN_ID,
            ],
        );

        $binaryIds = $connection->fetchFirstColumn($sql, ['limit' => $limit], ['limit' => ParameterType::INTEGER]);

        return DoctrineUuidUtils::binaryToStringArray($binaryIds, $platform);
    }
}
