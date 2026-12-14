<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Link;

use App\Application\Port\TaskGroup\TaskGroupTaskLinkInterface;
use App\Infrastructure\Persistence\Doctrine\DoctrineIdentityMap;
use App\Infrastructure\Persistence\Doctrine\Entity\TaskEntity;
use App\Infrastructure\Persistence\Doctrine\Entity\TaskGroupEntity;
use App\Infrastructure\Persistence\Doctrine\EntityReferenceAdapter;
use App\Infrastructure\Persistence\Doctrine\Utils\DoctrineUuidUtils;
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
        // The parent row must exist before its links are mapped.
        $this->entityManager->flush();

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

        $this->flushIfNotInTransaction();
    }

    public function attach(string $taskGroupId, string $taskId): void
    {
        $table = TaskGroupEntity::JOIN_TABLE_TASK;
        $group = TaskGroupEntity::JOIN_COLUMN_TASK_GROUP_ID;
        $task = TaskGroupEntity::JOIN_COLUMN_TASK_ID;

        $sql = <<<SQL
            INSERT INTO {$table} ({$group}, {$task})
            VALUES (:{$group}, :{$task}) ON CONFLICT DO NOTHING
            SQL;

        $this->entityManager->getConnection()->executeStatement(
            $sql,
            [$group => $taskGroupId, $task => $taskId],
        );

        $this->identityMap->forget(TaskGroupEntity::class, $taskGroupId);
    }

    public function detach(string $taskGroupId, string $taskId): void
    {
        $table = TaskGroupEntity::JOIN_TABLE_TASK;
        $group = TaskGroupEntity::JOIN_COLUMN_TASK_GROUP_ID;
        $task = TaskGroupEntity::JOIN_COLUMN_TASK_ID;

        $sql = <<<SQL
            DELETE FROM {$table} WHERE {$group} = :{$group} AND {$task} = :{$task}
            SQL;

        $this->entityManager->getConnection()->executeStatement(
            $sql,
            [$group => $taskGroupId, $task => $taskId],
        );

        $this->identityMap->forget(TaskGroupEntity::class, $taskGroupId);
    }

    public function contains(string $taskGroupId, string $taskId): bool
    {
        $connection = $this->entityManager->getConnection();
        $platform = $connection->getDatabasePlatform();

        $sql = sprintf(
            'SELECT 1 FROM %s WHERE %s = :%s AND %s = :%s LIMIT 1',
            TaskGroupEntity::JOIN_TABLE_TASK,
            TaskGroupEntity::JOIN_COLUMN_TASK_GROUP_ID,
            TaskGroupEntity::JOIN_COLUMN_TASK_GROUP_ID,
            TaskGroupEntity::JOIN_COLUMN_TASK_ID,
            TaskGroupEntity::JOIN_COLUMN_TASK_ID,
        );

        $exists = $connection->fetchOne(
            $sql,
            [
                TaskGroupEntity::JOIN_COLUMN_TASK_GROUP_ID => DoctrineUuidUtils::toDatabaseValue($taskGroupId, $platform),
                TaskGroupEntity::JOIN_COLUMN_TASK_ID => DoctrineUuidUtils::toDatabaseValue($taskId, $platform),
            ],
            [
                TaskGroupEntity::JOIN_COLUMN_TASK_GROUP_ID => DoctrineUuidUtils::bindingType(),
                TaskGroupEntity::JOIN_COLUMN_TASK_ID => DoctrineUuidUtils::bindingType(),
            ],
        );

        return $exists !== false && $exists !== null;
    }

    private function flushIfNotInTransaction(): void
    {
        if (!$this->entityManager->getConnection()->isTransactionActive()) {
            $this->entityManager->flush();
        }
    }
}
