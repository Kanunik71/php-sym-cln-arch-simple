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
use App\Infrastructure\Persistence\Doctrine\Relations\DoctrineRelations;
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
        DoctrineRelations $relations,
    ): AssetViewModel {
        $assetId = UidUtils::toString($entity->getId());
        $accountId = UidUtils::toString($entity->getAccountId());
        $tasks = $relations->assetTasks->get($assetId, $accountId);

        return new AssetViewModel(
            id: $assetId,
            owner: $this->ownerCard($entity, $urlProvider, $relations),
            name: $entity->getName(),
            taskIds: $this->extractTaskIds($tasks),
            price: MoneyVo::fromStorage($entity->getPrice())->toFloat(),
            type: $entity->getType(),
            createdAt: DateUtils::toAtom($entity->getCreatedAt()),
            inProgress: $this->isInProgress($tasks),
            mainImage: FileItemModelMapper::firstFromFileIds(
                $this->extractImageFileIds($relations->assetFiles->get($assetId)),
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
        DoctrineRelations $relations,
    ): array {
        return array_map(
            fn (AssetEntity $entity): AssetViewModel => $this->toViewModel($entity, $urlProvider, $relations),
            $entities,
        );
    }

    public function toDetailModel(
        AssetEntity $entity,
        FileDownloadUrlProviderInterface $urlProvider,
        DoctrineRelations $relations,
    ): AssetDetailModel {
        $assetId = UidUtils::toString($entity->getId());
        $accountId = UidUtils::toString($entity->getAccountId());
        $tasks = $relations->assetTasks->get($assetId, $accountId);
        $lightTasks = [];

        foreach ($tasks as $task) {
            $lightTasks[] = $this->taskMapper->toLightModel($task);
        }

        $imageFileIds = $this->extractImageFileIds($relations->assetFiles->get($assetId));

        return new AssetDetailModel(
            id: $assetId,
            owner: $this->ownerCard($entity, $urlProvider, $relations),
            name: $entity->getName(),
            tasks: $lightTasks,
            price: MoneyVo::fromStorage($entity->getPrice())->toFloat(),
            type: $entity->getType(),
            createdAt: DateUtils::toAtom($entity->getCreatedAt()),
            inProgress: $this->isInProgress($tasks),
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

    /**
     * @param list<TaskEntity> $tasks
     *
     * @return list<string>
     */
    private function extractTaskIds(array $tasks): array
    {
        $taskIds = [];

        foreach ($tasks as $task) {
            $taskIds[] = UidUtils::toString($task->getId());
        }

        return $taskIds;
    }

    /**
     * @param list<AssetFileEntity> $assetFiles
     *
     * @return list<string>
     */
    private function extractImageFileIds(array $assetFiles): array
    {
        $imageFileIds = [];

        foreach ($assetFiles as $assetFile) {
            $imageFileIds[] = UidUtils::toString($assetFile->getFileId());
        }

        return $imageFileIds;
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
        DoctrineRelations $relations,
    ): UserLightModel {
        $ownerId = UidUtils::toString($entity->getOwnerId());
        $owner = $relations->users->getById($ownerId);

        if ($owner === null || $owner->isDeleted()) {
            return UserLightModelMapper::deleted($ownerId);
        }

        return UserLightModelMapper::fromModel($this->userMapper->toModel($owner), $urlProvider);
    }
}
