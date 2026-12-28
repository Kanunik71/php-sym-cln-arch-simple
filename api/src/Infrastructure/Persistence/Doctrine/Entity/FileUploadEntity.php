<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Entity;

use App\Application\Enum\File\FileUploadStatusEnum;
use App\Application\Model\File\FileModel;
use App\Shared\Utils\UidUtils;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity]
#[ORM\Table(name: self::TABLE)]
#[ORM\UniqueConstraint(name: 'UNIQ_FILE_UPLOADS_STAGING_KEY', columns: [self::COLUMN_STAGING_KEY])]
#[ORM\Index(name: 'IDX_FILE_UPLOADS_OWNER', columns: [self::COLUMN_OWNER_ID])]
#[ORM\Index(name: 'IDX_FILE_UPLOADS_ACCOUNT_ID', columns: [self::COLUMN_ACCOUNT_ID])]
#[ORM\Index(name: 'IDX_FILE_UPLOADS_EXPIRES', columns: [self::COLUMN_EXPIRES_AT, self::COLUMN_ID], options: ['where' => '(('.self::COLUMN_STATUS.')::text = ANY ((ARRAY[\''.FileUploadStatusEnum::Pending->value.'\'::character varying, \''.FileUploadStatusEnum::Failed->value.'\'::character varying])::text[]))'])]
#[ORM\Index(name: 'IDX_FILE_UPLOADS_UPDATED', columns: [self::COLUMN_UPDATED_AT, self::COLUMN_ID], options: ['where' => '(('.self::COLUMN_STATUS.')::text = ANY ((ARRAY[\''.FileUploadStatusEnum::Confirming->value.'\'::character varying, \''.FileUploadStatusEnum::Completed->value.'\'::character varying])::text[]))'])]
class FileUploadEntity
{
    public const TABLE = 'file_uploads';

    /** Doctrine property names for DQL (not SQL column names). */
    public const FIELD_ID = 'id';
    public const FIELD_ACCOUNT_ID = 'accountId';
    public const FIELD_OWNER_ID = 'ownerId';
    public const FIELD_STATUS = 'status';
    public const FIELD_EXPIRES_AT = 'expiresAt';
    public const FIELD_UPDATED_AT = 'updatedAt';

    public const COLUMN_ID = 'id';
    public const COLUMN_ACCOUNT_ID = 'account_id';
    public const COLUMN_OWNER_ID = 'owner_id';
    public const COLUMN_ORIGINAL_NAME = 'original_name';
    public const COLUMN_MIME_TYPE = 'mime_type';
    public const COLUMN_SIZE_BYTES = 'size_bytes';
    public const COLUMN_STAGING_KEY = 'staging_key';
    public const COLUMN_STATUS = 'status';
    public const COLUMN_EXPIRES_AT = 'expires_at';
    public const COLUMN_CREATED_AT = 'created_at';
    public const COLUMN_UPDATED_AT = 'updated_at';

    #[ORM\Id]
    #[ORM\Column(name: self::COLUMN_ID, type: 'uuid', unique: true)]
    private Uuid $id;

    #[ORM\Column(name: self::COLUMN_ACCOUNT_ID, type: 'uuid')]
    private Uuid $accountId;

    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(name: self::COLUMN_OWNER_ID, referencedColumnName: 'id', nullable: false)]
    private UserEntity $owner;

    /** Read-only mirror of owner_id — hydrates without joining users. */
    #[ORM\Column(name: self::COLUMN_OWNER_ID, type: 'uuid', insertable: false, updatable: false)]
    private Uuid $ownerId;

    #[ORM\Column(name: self::COLUMN_ORIGINAL_NAME, length: FileModel::ORIGINAL_NAME_MAX_LENGTH)]
    private string $originalName = '';

    #[ORM\Column(name: self::COLUMN_MIME_TYPE, length: FileModel::MIME_TYPE_MAX_LENGTH)]
    private string $mimeType = '';

    #[ORM\Column(name: self::COLUMN_SIZE_BYTES, type: 'integer')]
    private int $sizeBytes = 0;

    #[ORM\Column(name: self::COLUMN_STAGING_KEY, length: FileModel::STORAGE_KEY_MAX_LENGTH, unique: true)]
    private string $stagingKey = '';

    #[ORM\Column(name: self::COLUMN_STATUS, type: 'string', enumType: FileUploadStatusEnum::class, length: 20)]
    private FileUploadStatusEnum $status = FileUploadStatusEnum::Pending;

    #[ORM\Column(name: self::COLUMN_EXPIRES_AT)]
    private DateTimeImmutable $expiresAt;

    #[ORM\Column(name: self::COLUMN_CREATED_AT)]
    private DateTimeImmutable $createdAt;

    #[ORM\Column(name: self::COLUMN_UPDATED_AT)]
    private DateTimeImmutable $updatedAt;

    public function __construct()
    {
        $this->id = UidUtils::generate();
        $now = new DateTimeImmutable();
        $this->expiresAt = $now;
        $this->createdAt = $now;
        $this->updatedAt = $now;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function setId(Uuid $id): self
    {
        $this->id = $id;

        return $this;
    }

    public function getAccountId(): Uuid
    {
        return $this->accountId;
    }

    public function setAccountId(Uuid $accountId): self
    {
        $this->accountId = $accountId;

        return $this;
    }

    public function getOwner(): UserEntity
    {
        return $this->owner;
    }

    public function setOwner(UserEntity $owner): self
    {
        $this->owner = $owner;
        $this->ownerId = $owner->getId();

        return $this;
    }

    public function getOwnerId(): Uuid
    {
        return $this->ownerId;
    }

    public function getOriginalName(): string
    {
        return $this->originalName;
    }

    public function setOriginalName(string $originalName): self
    {
        $this->originalName = $originalName;

        return $this;
    }

    public function getMimeType(): string
    {
        return $this->mimeType;
    }

    public function setMimeType(string $mimeType): self
    {
        $this->mimeType = $mimeType;

        return $this;
    }

    public function getSizeBytes(): int
    {
        return $this->sizeBytes;
    }

    public function setSizeBytes(int $sizeBytes): self
    {
        $this->sizeBytes = $sizeBytes;

        return $this;
    }

    public function getStagingKey(): string
    {
        return $this->stagingKey;
    }

    public function setStagingKey(string $stagingKey): self
    {
        $this->stagingKey = $stagingKey;

        return $this;
    }

    public function getStatus(): FileUploadStatusEnum
    {
        return $this->status;
    }

    public function setStatus(FileUploadStatusEnum $status): self
    {
        $this->status = $status;

        return $this;
    }

    public function getExpiresAt(): DateTimeImmutable
    {
        return $this->expiresAt;
    }

    public function setExpiresAt(DateTimeImmutable $expiresAt): self
    {
        $this->expiresAt = $expiresAt;

        return $this;
    }

    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function setCreatedAt(DateTimeImmutable $createdAt): self
    {
        $this->createdAt = $createdAt;

        return $this;
    }

    public function getUpdatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function setUpdatedAt(DateTimeImmutable $updatedAt): self
    {
        $this->updatedAt = $updatedAt;

        return $this;
    }
}
