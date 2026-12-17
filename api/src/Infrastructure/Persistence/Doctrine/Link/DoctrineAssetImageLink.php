<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Link;

use App\Application\Port\Asset\AssetImageLinkInterface;
use App\Infrastructure\Persistence\Doctrine\Entity\AssetEntity;
use App\Infrastructure\Persistence\Doctrine\Entity\AssetFileEntity;
use App\Infrastructure\Persistence\Doctrine\Entity\FileEntity;
use App\Infrastructure\Persistence\Doctrine\EntityReferenceAdapter;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;
use Symfony\Component\Uid\Uuid;

final readonly class DoctrineAssetImageLink implements AssetImageLinkInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private EntityReferenceAdapter $entityReference,
    ) {
    }

    public function replace(string $assetId, array $imageFileIds): void
    {
        $asset = $this->entityManager->find(AssetEntity::class, Uuid::fromString($assetId));

        if ($asset === null) {
            throw new LogicException(sprintf('Asset "%s" not found for image link replacement.', $assetId));
        }

        $asset->getAssetFiles()->clear();

        foreach ($imageFileIds as $position => $fileId) {
            $assetFile = new AssetFileEntity();
            $assetFile
                ->setAsset($asset)
                ->setFile($this->entityReference->getReference(FileEntity::class, Uuid::fromString($fileId)))
                ->setPosition($position);

            $asset->getAssetFiles()->add($assetFile);
        }
    }
}
