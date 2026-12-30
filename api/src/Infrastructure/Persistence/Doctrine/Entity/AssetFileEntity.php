<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Entity;

use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity]
#[ORM\Table(name: self::TABLE)]
class AssetFileEntity
{
    public const TABLE = 'asset_file';
    public const COLUMN_ASSET_ID = 'asset_id';
    public const COLUMN_FILE_ID = 'file_id';
    public const COLUMN_POSITION = 'position';

    /** Doctrine property names for DQL (not SQL column names). */
    public const FIELD_ASSET = 'asset';
    public const FIELD_POSITION = 'position';

    #[ORM\Id]
    #[ORM\ManyToOne(targetEntity: AssetEntity::class, inversedBy: 'assetFiles')]
    #[ORM\JoinColumn(name: self::COLUMN_ASSET_ID, referencedColumnName: 'id', nullable: false)]
    private AssetEntity $asset;

    #[ORM\Id]
    #[ORM\ManyToOne(targetEntity: FileEntity::class)]
    #[ORM\JoinColumn(name: self::COLUMN_FILE_ID, referencedColumnName: 'id', nullable: false)]
    private FileEntity $file;

    #[ORM\Column(type: 'integer')]
    private int $position = 0;

    public function getAsset(): AssetEntity
    {
        return $this->asset;
    }

    public function setAsset(AssetEntity $asset): self
    {
        $this->asset = $asset;

        return $this;
    }

    public function getFile(): FileEntity
    {
        return $this->file;
    }

    public function setFile(FileEntity $file): self
    {
        $this->file = $file;

        return $this;
    }

    public function getPosition(): int
    {
        return $this->position;
    }

    public function setPosition(int $position): self
    {
        $this->position = $position;

        return $this;
    }

    public function getFileId(): Uuid
    {
        return $this->file->getId();
    }
}
