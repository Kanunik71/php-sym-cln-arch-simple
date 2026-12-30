<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Mapper;

use App\Application\Mapper\Common\FileItemModelMapper;
use App\Application\Mapper\User\UserLightModelMapper;
use App\Application\Model\Asset\AssetModel;
use App\Application\Model\Asset\Read\AssetDetailModel;
use App\Application\Model\Asset\Read\AssetViewModel;
use App\Application\Model\User\Read\UserLightModel;
use App\Application\Port\File\FileDownloadUrlProviderInterface;
use App\Application\ValueObject\Common\MoneyVo;
use App\Infrastructure\Persistence\Doctrine\Entity\AssetEntity;
use App\Infrastructure\Persistence\Doctrine\Entity\AssetFileEntity;
use App\Infrastructure\Persistence\Doctrine\Entity\TaskEntity;
use App\Infrastructure\Persistence\Doctrine\Entity\UserEntity;
use App\Infrastructure\Persistence\Doctrine\EntityReferenceAdapter;
use App\Infrastructure\Persistence\Doctrine\Utils\DoctrineAssociationAssertUtils;
use App\Infrastructure\Persistence\Doctrine\Utils\DoctrineCollectionAssertUtils;
use App\Shared\Utils\DateUtils;
use App\Shared\Utils\UidUtils;
use Symfony\Component\Uid\Uuid;

final readonly class AssetMapper
{
    public function __construct(
        private EntityReferenceAdapter $entityReference,
        private TaskMapper $taskMapper,
        private UserMapper $userMapper,
    ) {
    }

    public function toModel(AssetEntity $entity): AssetModel
    {
        return new AssetModel(
            id: UidUtils::toString($entity->getId()),
            accountId: UidUtils::toString($entity->getAccountId()),
            name: $entity->getName(),
            price: MoneyVo::fromStorage($entity->getPrice()),
            type: $entity->getType(),
            ownerId: UidUtils::toString($entity->getOwnerId()),
            createdAt: $entity->getCreatedAt(),
            updatedAt: $entity->getUpdatedAt(),
        );
    }

    /**
     * @param list<AssetEntity> $entities
     *
     * @return list<AssetModel>
     */
    public function toModelArray(array $entities): array
    {
        return array_map(
            fn (AssetEntity $entity): AssetModel => $this->toModel($entity),
            $entities,
        );
    }

    /**
     * @param list<AssetEntity> $entities
     *
     * @return array<string, AssetModel>
     */
    public function toModelMap(array $entities): array
    {
        $modelsById = [];

        foreach ($entities as $entity) {
            $model = $this->toModel($entity);
            $modelsById[$model->id] = $model;
        }

        return $modelsById;
    }

    public function toViewModel(
        AssetEntity $entity,
        FileDownloadUrlProviderInterface $urlProvider,
    ): AssetViewModel {
        return new AssetViewModel(
            id: UidUtils::toString($entity->getId()),
            owner: $this->ownerCard($entity, $urlProvider),
            name: $entity->getName(),
            taskIds: $this->extractTaskIds($entity),
            price: MoneyVo::fromStorage($entity->getPrice())->toFloat(),
            type: $entity->getType(),
            createdAt: DateUtils::toAtom($entity->getCreatedAt()),
            inProgress: $this->isInProgress($entity->getTasks()),
            mainImage: FileItemModelMapper::firstFromFileIds(
                $this->extractImageFileIds($entity),
                $urlProvider,
            ),
        );
    }

    /**
     * @param list<AssetEntity> $entities
     *
     * @return list<AssetViewModel>
     */
    public function toViewModelArray(
        array $entities,
        FileDownloadUrlProviderInterface $urlProvider,
    ): array {
        return array_map(
            fn (AssetEntity $entity): AssetViewModel => $this->toViewModel($entity, $urlProvider),
            $entities,
        );
    }

    public function toDetailModel(
        AssetEntity $entity,
        FileDownloadUrlProviderInterface $urlProvider,
    ): AssetDetailModel {
        DoctrineCollectionAssertUtils::assertInitialized(
            $entity->getTasks(),
            AssetEntity::class.'::'.AssetEntity::FIELD_TASKS,
        );

        $tasks = [];
        $imageFileIds = [];

        foreach ($entity->getTasks() as $task) {
            $tasks[] = $this->taskMapper->toLightModel($task);
        }

        foreach ($this->sortedAssetFiles($entity) as $assetFile) {
            $imageFileIds[] = UidUtils::toString($assetFile->getFileId());
        }

        return new AssetDetailModel(
            id: UidUtils::toString($entity->getId()),
            owner: $this->ownerCard($entity, $urlProvider),
            name: $entity->getName(),
            tasks: $tasks,
            price: MoneyVo::fromStorage($entity->getPrice())->toFloat(),
            type: $entity->getType(),
            createdAt: DateUtils::toAtom($entity->getCreatedAt()),
            inProgress: $this->isInProgress($entity->getTasks()),
            images: FileItemModelMapper::fromFileIds($imageFileIds, $urlProvider),
        );
    }

    public function toEntity(
        AssetModel $asset,
        ?AssetEntity $entity = null,
    ): AssetEntity {
        $entity ??= new AssetEntity();
        $entity->setId(Uuid::fromString($asset->id));

        $entity
            ->setAccountId(Uuid::fromString($asset->accountId))
            ->setOwner($this->entityReference->getReference(UserEntity::class, Uuid::fromString($asset->ownerId)))
            ->setName($asset->name)
            ->setPrice($asset->price->toString())
            ->setType($asset->type)
            ->setCreatedAt($asset->createdAt)
            ->setUpdatedAt($asset->updatedAt);

        return $entity;
    }

    /** @return list<string> */
    public function extractTaskIds(AssetEntity $entity): array
    {
        DoctrineCollectionAssertUtils::assertInitialized(
            $entity->getTasks(),
            AssetEntity::class.'::'.AssetEntity::FIELD_TASKS,
        );

        $taskIds = [];
        foreach ($entity->getTasks() as $task) {
            $taskIds[] = UidUtils::toString($task->getId());
        }

        return $taskIds;
    }

    /**
     * @return list<string>
     */
    private function extractImageFileIds(AssetEntity $entity): array
    {
        $imageFileIds = [];

        foreach ($this->sortedAssetFiles($entity) as $assetFile) {
            $imageFileIds[] = UidUtils::toString($assetFile->getFileId());
        }

        return $imageFileIds;
    }

    /**
     * @return list<AssetFileEntity>
     */
    private function sortedAssetFiles(AssetEntity $entity): array
    {
        $collection = $entity->getAssetFiles();

        DoctrineCollectionAssertUtils::assertInitialized(
            $collection,
            AssetEntity::class.'::'.AssetEntity::FIELD_ASSET_FILES,
        );

        $assetFiles = $collection->toArray();

        usort(
            $assetFiles,
            static fn (AssetFileEntity $left, AssetFileEntity $right): int => $left->getPosition() <=> $right->getPosition(),
        );

        return $assetFiles;
    }

    /** @param iterable<TaskEntity> $tasks */
    private function isInProgress(iterable $tasks): bool
    {
        foreach ($tasks as $task) {
            if ($task->getStatus()->keepsAssetInProgress()) {
                return true;
            }
        }

        return false;
    }

    private function ownerCard(
        AssetEntity $entity,
        FileDownloadUrlProviderInterface $urlProvider,
    ): UserLightModel {
        $owner = $entity->getOwner();

        DoctrineAssociationAssertUtils::assertInitialized(
            $owner,
            AssetEntity::class.'::'.AssetEntity::FIELD_OWNER,
        );

        if ($owner === null || $owner->isDeleted()) {
            return UserLightModelMapper::deleted(UidUtils::toString($entity->getOwnerId()));
        }

        return UserLightModelMapper::fromModel($this->userMapper->toModel($owner), $urlProvider);
    }
}
