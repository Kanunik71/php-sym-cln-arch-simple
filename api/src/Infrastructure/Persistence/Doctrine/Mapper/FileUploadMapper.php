<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Mapper;

use App\Application\Model\File\FileUploadModel;
use App\Infrastructure\Persistence\Doctrine\Entity\FileUploadEntity;
use App\Infrastructure\Persistence\Doctrine\Entity\UserEntity;
use App\Infrastructure\Persistence\Doctrine\EntityReferenceAdapter;
use App\Shared\Utils\UidUtils;
use Symfony\Component\Uid\Uuid;

final readonly class FileUploadMapper
{
    public function __construct(
        private EntityReferenceAdapter $entityReference,
    ) {
    }

    public function toModel(FileUploadEntity $entity): FileUploadModel
    {
        return new FileUploadModel(
            id: UidUtils::toString($entity->getId()),
            accountId: UidUtils::toString($entity->getAccountId()),
            ownerId: UidUtils::toString($entity->getOwnerId()),
            originalName: $entity->getOriginalName(),
            mimeType: $entity->getMimeType(),
            sizeBytes: $entity->getSizeBytes(),
            stagingKey: $entity->getStagingKey(),
            status: $entity->getStatus(),
            expiresAt: $entity->getExpiresAt(),
            createdAt: $entity->getCreatedAt(),
            updatedAt: $entity->getUpdatedAt(),
        );
    }

    /**
     * @param list<FileUploadEntity> $entities
     *
     * @return array<string, FileUploadModel>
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

    public function toEntity(FileUploadModel $upload, ?FileUploadEntity $entity = null): FileUploadEntity
    {
        $entity ??= new FileUploadEntity();
        $entity
            ->setId(Uuid::fromString($upload->id))
            ->setAccountId(Uuid::fromString($upload->accountId))
            ->setOwner($this->entityReference->getReference(UserEntity::class, Uuid::fromString($upload->ownerId)))
            ->setOriginalName($upload->originalName)
            ->setMimeType($upload->mimeType)
            ->setSizeBytes($upload->sizeBytes)
            ->setStagingKey($upload->stagingKey)
            ->setStatus($upload->status)
            ->setExpiresAt($upload->expiresAt)
            ->setCreatedAt($upload->createdAt)
            ->setUpdatedAt($upload->updatedAt);

        return $entity;
    }
}
