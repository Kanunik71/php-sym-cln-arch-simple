<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Link;

use App\Application\Port\Asset\AssetTaskLinkInterface;
use App\Infrastructure\Persistence\Doctrine\DoctrineIdentityMap;
use App\Infrastructure\Persistence\Doctrine\Entity\AssetEntity;
use App\Infrastructure\Persistence\Doctrine\Entity\TaskEntity;
use App\Infrastructure\Persistence\Doctrine\EntityReferenceAdapter;
use App\Infrastructure\Persistence\Doctrine\Utils\DoctrineUuidUtils;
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

    public function listTaskIds(string $assetId): array
    {
        $connection = $this->entityManager->getConnection();
        $platform = $connection->getDatabasePlatform();

        $sql = strtr(
            <<<'SQL'
                SELECT {task} FROM {table} WHERE {asset} = :asset
                SQL,
            [
                '{task}' => AssetEntity::JOIN_COLUMN_TASK_ID,
                '{table}' => AssetEntity::JOIN_TABLE_TASK,
                '{asset}' => AssetEntity::JOIN_COLUMN_ASSET_ID,
            ],
        );

        $taskIds = $connection->fetchFirstColumn(
            $sql,
            ['asset' => DoctrineUuidUtils::toDatabaseValue($assetId, $platform)],
            ['asset' => DoctrineUuidUtils::bindingType()],
        );

        return DoctrineUuidUtils::binaryToStringArray($taskIds, $platform);
    }

    public function listAssetIdsByTaskId(string $taskId): array
    {
        $connection = $this->entityManager->getConnection();
        $platform = $connection->getDatabasePlatform();

        $sql = strtr(
            <<<'SQL'
                SELECT {asset} FROM {table} WHERE {task} = :task
                SQL,
            [
                '{asset}' => AssetEntity::JOIN_COLUMN_ASSET_ID,
                '{table}' => AssetEntity::JOIN_TABLE_TASK,
                '{task}' => AssetEntity::JOIN_COLUMN_TASK_ID,
            ],
        );

        $assetIds = $connection->fetchFirstColumn(
            $sql,
            ['task' => DoctrineUuidUtils::toDatabaseValue($taskId, $platform)],
            ['task' => DoctrineUuidUtils::bindingType()],
        );

        return DoctrineUuidUtils::binaryToStringArray($assetIds, $platform);
    }

    public function belongsToTask(string $assetId, string $taskId): bool
    {
        $connection = $this->entityManager->getConnection();
        $platform = $connection->getDatabasePlatform();

        $sql = strtr(
            <<<'SQL'
                SELECT 1 FROM {table} WHERE {asset} = :asset AND {task} = :task LIMIT 1
                SQL,
            [
                '{table}' => AssetEntity::JOIN_TABLE_TASK,
                '{asset}' => AssetEntity::JOIN_COLUMN_ASSET_ID,
                '{task}' => AssetEntity::JOIN_COLUMN_TASK_ID,
            ],
        );

        $exists = $connection->fetchOne(
            $sql,
            [
                'asset' => DoctrineUuidUtils::toDatabaseValue($assetId, $platform),
                'task' => DoctrineUuidUtils::toDatabaseValue($taskId, $platform),
            ],
            [
                'asset' => DoctrineUuidUtils::bindingType(),
                'task' => DoctrineUuidUtils::bindingType(),
            ],
        );

        return $exists !== false && $exists !== null;
    }
}
