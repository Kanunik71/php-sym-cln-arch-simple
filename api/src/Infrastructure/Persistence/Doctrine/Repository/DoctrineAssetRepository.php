<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Repository;

use App\Application\Model\Asset\AssetModel;
use App\Application\Model\Asset\Read\AssetDetailModel;
use App\Application\Model\Asset\Read\AssetPageModel;
use App\Application\Model\Asset\Read\AssetViewModel;
use App\Application\Model\Common\PaginationModel;
use App\Application\Port\Asset\AssetLockInterface;
use App\Application\Port\Asset\AssetRepositoryInterface;
use App\Application\Port\File\FileDownloadUrlProviderInterface;
use App\Infrastructure\Persistence\Doctrine\DoctrineIdentityMap;
use App\Infrastructure\Persistence\Doctrine\Entity\AssetEntity;
use App\Infrastructure\Persistence\Doctrine\Mapper\AssetMapper;
use App\Infrastructure\Persistence\Doctrine\Query\Asset\AssetEntityFetcher;
use App\Infrastructure\Persistence\Doctrine\Relations\Asset\AssetRelationsLoader;
use App\Infrastructure\Persistence\Doctrine\Utils\DoctrineUuidUtils;
use App\Shared\Utils\ArrayUtils;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;

final readonly class DoctrineAssetRepository implements AssetRepositoryInterface, AssetLockInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private AssetMapper $assetMapper,
        private AssetEntityFetcher $assetEntityFetcher,
        private FileDownloadUrlProviderInterface $fileDownloadUrlProvider,
        private DoctrineIdentityMap $identityMap,
        private AssetRelationsLoader $assetRelationsLoader,
    ) {
    }

    public function save(AssetModel $asset): AssetModel
    {
        $entity = $this->assetEntityFetcher->findById($asset->id, $asset->accountId);

        $entity = $this->assetMapper->toEntity($asset, $entity);
        $this->entityManager->persist($entity);

        return $this->assetMapper->toModel($entity);
    }

    public function update(AssetModel $asset): AssetModel
    {
        return $this->save($asset);
    }

    public function findById(string $id, string $accountId): ?AssetModel
    {
        $entity = $this->assetEntityFetcher->findById($id, $accountId);

        return $entity !== null ? $this->assetMapper->toModel($entity) : null;
    }

    public function findView(string $id, string $accountId): ?AssetViewModel
    {
        $entity = $this->assetEntityFetcher->findById($id, $accountId);

        if ($entity === null) {
            return null;
        }

        $relations = $this->assetRelationsLoader->prepareView([$entity], $accountId);
        $relations->load();

        return $this->assetMapper->toViewModel($entity, $this->fileDownloadUrlProvider, $relations);
    }

    public function findDetail(string $id, string $accountId): ?AssetDetailModel
    {
        $entity = $this->assetEntityFetcher->findById($id, $accountId);

        if ($entity === null) {
            return null;
        }

        $relations = $this->assetRelationsLoader->prepareDetail([$entity], $accountId);
        $relations->load();

        return $this->assetMapper->toDetailModel($entity, $this->fileDownloadUrlProvider, $relations);
    }

    public function listViewPageByOwnerId(string $accountId, string $ownerId, PaginationModel $pagination): AssetPageModel
    {
        $entities = $this->assetEntityFetcher->listPageByOwnerId($accountId, $ownerId, $pagination);
        $relations = $this->assetRelationsLoader->prepareView($entities, $accountId);
        $relations->load();

        return new AssetPageModel(
            items: $this->assetMapper->toViewModelArray($entities, $this->fileDownloadUrlProvider, $relations),
            total: $this->assetEntityFetcher->countByOwnerId($accountId, $ownerId),
            page: $pagination->page,
            perPage: $pagination->perPage,
        );
    }

    public function listViewsByTaskId(string $taskId, string $accountId): array
    {
        $entities = $this->assetEntityFetcher->listByTaskId($taskId, $accountId);
        $relations = $this->assetRelationsLoader->prepareView($entities, $accountId);
        $relations->load();

        return $this->assetMapper->toViewModelArray($entities, $this->fileDownloadUrlProvider, $relations);
    }

    public function listByOwnerId(string $accountId, string $ownerId): array
    {
        return $this->assetMapper->toModelArray(
            $this->assetEntityFetcher->listByOwnerId($accountId, $ownerId),
        );
    }

    public function deleteByIds(array $assetIds): void
    {
        $assetIds = ArrayUtils::uniquePreservingOrder($assetIds);

        if ($assetIds === []) {
            return;
        }

        $connection = $this->entityManager->getConnection();
        $platform = $connection->getDatabasePlatform();
        [$placeholders, $params, $types] = DoctrineUuidUtils::expandInList($assetIds, $platform, 'deleteAssetId');

        $sql = strtr(
            'UPDATE {table} SET {deleted_at} = :deletedAt, {version} = {version} + 1 WHERE {id} IN ({placeholders}) AND {deleted_at} IS NULL',
            [
                '{table}' => AssetEntity::TABLE,
                '{id}' => AssetEntity::COLUMN_ID,
                '{deleted_at}' => AssetEntity::COLUMN_DELETED_AT,
                '{version}' => AssetEntity::COLUMN_VERSION,
                '{placeholders}' => implode(', ', $placeholders),
            ],
        );

        $connection->executeStatement(
            $sql,
            ['deletedAt' => new DateTimeImmutable(), ...$params],
            ['deletedAt' => Types::DATETIME_IMMUTABLE, ...$types],
        );

        foreach ($assetIds as $assetId) {
            $this->identityMap->forget(AssetEntity::class, $assetId);
        }
    }

    public function lockForUpdateByIds(array $ids): array
    {
        return $this->assetMapper->toModelMap($this->assetEntityFetcher->lockForUpdateByIds($ids));
    }

    public function lockForKeyShareByIds(array $ids): array
    {
        return $this->assetMapper->toModelMap($this->assetEntityFetcher->lockForKeyShareByIds($ids));
    }
}
