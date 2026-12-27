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
}
