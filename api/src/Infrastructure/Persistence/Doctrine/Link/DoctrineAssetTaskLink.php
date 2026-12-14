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
        // The parent row must exist before its links are mapped.
        $this->entityManager->flush();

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

        $this->flushIfNotInTransaction();
    }

    public function attach(string $assetId, string $taskId): void
    {
        $table = AssetEntity::JOIN_TABLE_TASK;
        $asset = AssetEntity::JOIN_COLUMN_ASSET_ID;
        $task = AssetEntity::JOIN_COLUMN_TASK_ID;

        $sql = <<<SQL
            INSERT INTO {$table} ({$asset}, {$task})
            VALUES (:{$asset}, :{$task}) ON CONFLICT DO NOTHING
            SQL;

        $this->entityManager->getConnection()->executeStatement(
            $sql,
            [$asset => $assetId, $task => $taskId],
        );

        $this->identityMap->forget(AssetEntity::class, $assetId);
    }

    public function detach(string $assetId, string $taskId): void
    {
        $table = AssetEntity::JOIN_TABLE_TASK;
        $asset = AssetEntity::JOIN_COLUMN_ASSET_ID;
        $task = AssetEntity::JOIN_COLUMN_TASK_ID;

        $sql = <<<SQL
            DELETE FROM {$table} WHERE {$asset} = :{$asset} AND {$task} = :{$task}
            SQL;

        $this->entityManager->getConnection()->executeStatement(
            $sql,
            [$asset => $assetId, $task => $taskId],
        );

        $this->identityMap->forget(AssetEntity::class, $assetId);
    }

    public function listTaskIds(string $assetId): array
    {
        $connection = $this->entityManager->getConnection();
        $platform = $connection->getDatabasePlatform();

        $sql = sprintf(
            'SELECT %s FROM %s WHERE %s = :%s',
            AssetEntity::JOIN_COLUMN_TASK_ID,
            AssetEntity::JOIN_TABLE_TASK,
            AssetEntity::JOIN_COLUMN_ASSET_ID,
            AssetEntity::JOIN_COLUMN_ASSET_ID,
        );

        $taskIds = $connection->fetchFirstColumn(
            $sql,
            [AssetEntity::JOIN_COLUMN_ASSET_ID => DoctrineUuidUtils::toDatabaseValue($assetId, $platform)],
            [AssetEntity::JOIN_COLUMN_ASSET_ID => DoctrineUuidUtils::bindingType()],
        );

        return DoctrineUuidUtils::binaryToStringArray($taskIds, $platform);
    }

    public function listAssetIdsByTaskId(string $taskId): array
    {
        $connection = $this->entityManager->getConnection();
        $platform = $connection->getDatabasePlatform();

        $sql = sprintf(
            'SELECT %s FROM %s WHERE %s = :%s',
            AssetEntity::JOIN_COLUMN_ASSET_ID,
            AssetEntity::JOIN_TABLE_TASK,
            AssetEntity::JOIN_COLUMN_TASK_ID,
            AssetEntity::JOIN_COLUMN_TASK_ID,
        );

        $assetIds = $connection->fetchFirstColumn(
            $sql,
            [AssetEntity::JOIN_COLUMN_TASK_ID => DoctrineUuidUtils::toDatabaseValue($taskId, $platform)],
            [AssetEntity::JOIN_COLUMN_TASK_ID => DoctrineUuidUtils::bindingType()],
        );

        return DoctrineUuidUtils::binaryToStringArray($assetIds, $platform);
    }

    public function belongsToTask(string $assetId, string $taskId): bool
    {
        $connection = $this->entityManager->getConnection();
        $platform = $connection->getDatabasePlatform();

        $sql = sprintf(
            'SELECT 1 FROM %s WHERE %s = :%s AND %s = :%s LIMIT 1',
            AssetEntity::JOIN_TABLE_TASK,
            AssetEntity::JOIN_COLUMN_ASSET_ID,
            AssetEntity::JOIN_COLUMN_ASSET_ID,
            AssetEntity::JOIN_COLUMN_TASK_ID,
            AssetEntity::JOIN_COLUMN_TASK_ID,
        );

        $exists = $connection->fetchOne(
            $sql,
            [
                AssetEntity::JOIN_COLUMN_ASSET_ID => DoctrineUuidUtils::toDatabaseValue($assetId, $platform),
                AssetEntity::JOIN_COLUMN_TASK_ID => DoctrineUuidUtils::toDatabaseValue($taskId, $platform),
            ],
            [
                AssetEntity::JOIN_COLUMN_ASSET_ID => DoctrineUuidUtils::bindingType(),
                AssetEntity::JOIN_COLUMN_TASK_ID => DoctrineUuidUtils::bindingType(),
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
