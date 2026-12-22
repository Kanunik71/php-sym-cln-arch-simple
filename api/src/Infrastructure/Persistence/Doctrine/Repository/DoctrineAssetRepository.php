<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Repository;

use App\Application\Exception\Asset\AssetNotFoundException;
use App\Application\Model\Asset\AssetModel;
use App\Application\Model\Asset\Read\AssetDetailModel;
use App\Application\Model\Asset\Read\AssetPageModel;
use App\Application\Model\Asset\Read\AssetViewModel;
use App\Application\Model\Common\PaginationModel;
use App\Application\Port\Asset\AssetLockInterface;
use App\Application\Port\Asset\AssetRepositoryInterface;
use App\Application\Port\File\FileDownloadUrlProviderInterface;
use App\Infrastructure\Persistence\Doctrine\Mapper\AssetMapper;
use App\Infrastructure\Persistence\Doctrine\Query\Asset\AssetEntityFetcher;
use Doctrine\ORM\EntityManagerInterface;

final readonly class DoctrineAssetRepository implements AssetRepositoryInterface, AssetLockInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private AssetMapper $assetMapper,
        private AssetEntityFetcher $assetEntityFetcher,
        private FileDownloadUrlProviderInterface $fileDownloadUrlProvider,
    ) {
    }

    public function save(AssetModel $asset): AssetModel
    {
        $entity = $this->assetEntityFetcher->findById($asset->id);

        $entity = $this->assetMapper->toEntity($asset, $entity);
        $this->entityManager->persist($entity);

        return $this->assetMapper->toModel($entity);
    }

    public function update(AssetModel $asset): AssetModel
    {
        $entity = $this->assetEntityFetcher->findById($asset->id)
            ?? throw AssetNotFoundException::forResource($asset->id);

        $entity = $this->assetMapper->toEntity($asset, $entity);
        $this->entityManager->persist($entity);

        return $this->assetMapper->toModel($entity);
    }

    public function findById(string $id): ?AssetModel
    {
        $entity = $this->assetEntityFetcher->findById($id);

        return $entity !== null ? $this->assetMapper->toModel($entity) : null;
    }

    public function findView(string $id): ?AssetViewModel
    {
        $entity = $this->assetEntityFetcher->findViewById($id);

        if ($entity === null) {
            return null;
        }

        return $this->assetMapper->toViewModel($entity, $this->fileDownloadUrlProvider);
    }

    public function findDetail(string $id): ?AssetDetailModel
    {
        $entity = $this->assetEntityFetcher->findDetailById($id);

        if ($entity === null) {
            return null;
        }

        return $this->assetMapper->toDetailModel($entity, $this->fileDownloadUrlProvider);
    }

    public function listViewPageByOwnerId(string $ownerId, PaginationModel $pagination): AssetPageModel
    {
        return new AssetPageModel(
            items: $this->assetMapper->toViewModelArray(
                $this->assetEntityFetcher->listViewPageByOwnerId($ownerId, $pagination),
                $this->fileDownloadUrlProvider,
            ),
            total: $this->assetEntityFetcher->countByOwnerId($ownerId),
            page: $pagination->page,
            perPage: $pagination->perPage,
        );
    }

    public function listViewsByTaskId(string $taskId): array
    {
        return $this->assetMapper->toViewModelArray(
            $this->assetEntityFetcher->listViewByTaskId($taskId),
            $this->fileDownloadUrlProvider,
        );
    }

    public function listByOwnerId(string $ownerId): array
    {
        return $this->assetMapper->toModelArray($this->assetEntityFetcher->listByOwnerId($ownerId));
    }

    public function listByOwnerIdBatch(string $ownerId, string $cursor, int $limit): array
    {
        return $this->assetMapper->toModelArray(
            $this->assetEntityFetcher->listByOwnerIdBatch($ownerId, $cursor, $limit),
        );
    }

    public function listFileIds(string $assetId): array
    {
        $entity = $this->assetEntityFetcher->findViewById($assetId);

        if ($entity === null) {
            throw AssetNotFoundException::forResource($assetId);
        }

        return $this->assetMapper->extractImageFileIds($entity);
    }

    public function lockForUpdateByIds(array $ids): array
    {
        return $this->assetMapper->toModelMap($this->assetEntityFetcher->lockForUpdateByIds($ids));
    }

    public function lockForKeyShareByIds(array $ids): array
    {
        return $this->assetMapper->toModelMap($this->assetEntityFetcher->lockForKeyShareByIds($ids));
    }

    public function delete(AssetModel $asset): void
    {
        $entity = $this->assetEntityFetcher->findViewById($asset->id);

        if ($entity === null) {
            return;
        }

        $this->entityManager->remove($entity);
    }
}
