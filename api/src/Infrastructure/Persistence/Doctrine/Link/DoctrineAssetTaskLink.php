<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Link;

use App\Application\Port\Asset\AssetTaskLinkInterface;
use App\Infrastructure\Persistence\Doctrine\DoctrineIdentityMap;
use App\Infrastructure\Persistence\Doctrine\Entity\AssetEntity;
use App\Infrastructure\Persistence\Doctrine\Entity\TaskEntity;
use App\Infrastructure\Persistence\Doctrine\EntityReferenceAdapter;
use App\Infrastructure\Persistence\Doctrine\Utils\DoctrineUuidUtils;
use App\Shared\Utils\ArrayUtils;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;
use Symfony\Component\Uid\Uuid;

final readonly class DoctrineAssetTaskLink implements AssetTaskLinkInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private EntityReferenceAdapter $entityReference,
        private DoctrineIdentityMap $identityMap,
    ) {
    }

    public function replace(string $assetId, array $taskIds): void
    {
        $asset = $this->entityManager->find(AssetEntity::class, Uuid::fromString($assetId));

        if ($asset === null) {
            throw new LogicException(sprintf('Asset "%s" not found for link replacement.', $assetId));
        }

        $asset->getTasks()->clear();

        foreach ($taskIds as $taskId) {
            $asset->getTasks()->add(
                $this->entityReference->getReference(TaskEntity::class, Uuid::fromString($taskId)),
            );
        }
    }

    public function attach(string $assetId, string $taskId): void
    {
        $sql = strtr(
            <<<'SQL'
                INSERT INTO {table} ({asset}, {task})
                VALUES (:asset, :task) ON CONFLICT DO NOTHING
                SQL,
            [
                '{table}' => AssetEntity::JOIN_TABLE_TASK,
                '{asset}' => AssetEntity::JOIN_COLUMN_ASSET_ID,
                '{task}' => AssetEntity::JOIN_COLUMN_TASK_ID,
            ],
        );

        $this->entityManager->getConnection()->executeStatement(
            $sql,
            ['asset' => $assetId, 'task' => $taskId],
        );

        $this->identityMap->forget(AssetEntity::class, $assetId);
    }

    public function detach(string $assetId, string $taskId): void
    {
        $sql = strtr(
            <<<'SQL'
                DELETE FROM {table} WHERE {asset} = :asset AND {task} = :task
                SQL,
            [
                '{table}' => AssetEntity::JOIN_TABLE_TASK,
                '{asset}' => AssetEntity::JOIN_COLUMN_ASSET_ID,
                '{task}' => AssetEntity::JOIN_COLUMN_TASK_ID,
            ],
        );

        $this->entityManager->getConnection()->executeStatement(
            $sql,
            ['asset' => $assetId, 'task' => $taskId],
        );

        $this->identityMap->forget(AssetEntity::class, $assetId);
    }

    public function detachByTaskId(string $taskId): void
    {
        $sql = strtr(
            'DELETE FROM {table} WHERE {task} = :task',
            [
                '{table}' => AssetEntity::JOIN_TABLE_TASK,
                '{task}' => AssetEntity::JOIN_COLUMN_TASK_ID,
            ],
        );

        $this->entityManager->getConnection()->executeStatement(
            $sql,
            ['task' => $taskId],
        );
    }

    public function detachByAssetIds(array $assetIds): void
    {
        $assetIds = ArrayUtils::uniquePreservingOrder($assetIds);

        if ($assetIds === []) {
            return;
        }

        $connection = $this->entityManager->getConnection();
        $platform = $connection->getDatabasePlatform();
        [$placeholders, $params, $types] = DoctrineUuidUtils::expandInList($assetIds, $platform, 'detachAssetId');

        $sql = strtr(
            'DELETE FROM {table} WHERE {asset} IN ({placeholders})',
            [
                '{table}' => AssetEntity::JOIN_TABLE_TASK,
                '{asset}' => AssetEntity::JOIN_COLUMN_ASSET_ID,
                '{placeholders}' => implode(', ', $placeholders),
            ],
        );

        $connection->executeStatement($sql, $params, $types);
    }

    public function deleteOrphanedBatch(int $limit): int
    {
        $connection = $this->entityManager->getConnection();

        $sql = strtr(
            <<<'SQL'
                WITH batch AS (
                    SELECT at.{asset_id}, at.{task_id}
                    FROM {asset_task} at
                    WHERE NOT EXISTS (
                            SELECT 1 FROM {assets} a
                            WHERE a.{asset_pk} = at.{asset_id} AND a.{asset_deleted_at} IS NULL
                        )
                       OR NOT EXISTS (
                            SELECT 1 FROM {tasks} t
                            WHERE t.{task_pk} = at.{task_id} AND t.{task_deleted_at} IS NULL
                        )
                    ORDER BY at.{asset_id}, at.{task_id}
                    LIMIT :limit
                    FOR UPDATE SKIP LOCKED
                )
                DELETE FROM {asset_task} at
                USING batch b
                WHERE at.{asset_id} = b.{asset_id}
                  AND at.{task_id} = b.{task_id}
                SQL,
            [
                '{asset_task}' => AssetEntity::JOIN_TABLE_TASK,
                '{asset_id}' => AssetEntity::JOIN_COLUMN_ASSET_ID,
                '{task_id}' => AssetEntity::JOIN_COLUMN_TASK_ID,
                '{assets}' => AssetEntity::TABLE,
                '{asset_pk}' => AssetEntity::COLUMN_ID,
                '{asset_deleted_at}' => AssetEntity::COLUMN_DELETED_AT,
                '{tasks}' => TaskEntity::TABLE,
                '{task_pk}' => TaskEntity::COLUMN_ID,
                '{task_deleted_at}' => TaskEntity::COLUMN_DELETED_AT,
            ],
        );

        return (int) $connection->executeStatement($sql, ['limit' => $limit], ['limit' => ParameterType::INTEGER]);
    }
}
