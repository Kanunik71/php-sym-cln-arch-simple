<?php

declare(strict_types=1);

namespace App\Application\Model\File;

use App\Application\Enum\File\FileUploadStatusEnum;
use App\Application\Exception\ValidationException;
use App\Application\Utils\Wire\StringAssertUtils;
use App\Shared\Utils\UidUtils;
use DateTimeImmutable;

/**
 * Persistence model of a pending upload session (file_uploads table).
 */
final readonly class FileUploadModel
{
    public const STAGING_PREFIX = 'tmp/';

    public string $originalName;
    public string $mimeType;
    public string $stagingKey;

    public function __construct(
        public string $id,
        public string $accountId,
        public string $ownerId,
        string $originalName,
        string $mimeType,
        public int $sizeBytes,
        string $stagingKey,
        public FileUploadStatusEnum $status,
        public DateTimeImmutable $expiresAt,
        public DateTimeImmutable $createdAt,
        public DateTimeImmutable $updatedAt,
    ) {
        $this->originalName = StringAssertUtils::notBlankMaxLength(
            $originalName,
            FileModel::ORIGINAL_NAME_MAX_LENGTH,
            'Upload original name',
        );
        $this->mimeType = StringAssertUtils::notBlankMaxLength(
            $mimeType,
            FileModel::MIME_TYPE_MAX_LENGTH,
            'Upload mime type',
        );
        $this->stagingKey = StringAssertUtils::notBlankMaxLength(
            $stagingKey,
            FileModel::STORAGE_KEY_MAX_LENGTH,
            'Upload staging key',
        );

        if ($sizeBytes <= 0) {
            throw new ValidationException('Upload size must be positive.');
        }
    }

    public static function createPending(
        string $accountId,
        string $ownerId,
        string $originalName,
        string $mimeType,
        int $sizeBytes,
        DateTimeImmutable $expiresAt,
    ): self {
        $id = UidUtils::generateString();
        $now = new DateTimeImmutable();

        return new self(
            id: $id,
            accountId: $accountId,
            ownerId: $ownerId,
            originalName: $originalName,
            mimeType: $mimeType,
            sizeBytes: $sizeBytes,
            stagingKey: self::stagingKey($id),
            status: FileUploadStatusEnum::Pending,
            expiresAt: $expiresAt,
            createdAt: $now,
            updatedAt: $now,
        );
    }

    public static function stagingKey(string $id): string
    {
        return self::STAGING_PREFIX.$id;
    }

    public function isExpired(DateTimeImmutable $now): bool
    {
        return $this->expiresAt <= $now;
    }

    public function withStatus(FileUploadStatusEnum $status): self
    {
        return new self(
            id: $this->id,
            accountId: $this->accountId,
            ownerId: $this->ownerId,
            originalName: $this->originalName,
            mimeType: $this->mimeType,
            sizeBytes: $this->sizeBytes,
            stagingKey: $this->stagingKey,
            status: $status,
            expiresAt: $this->expiresAt,
            createdAt: $this->createdAt,
            updatedAt: new DateTimeImmutable(),
        );
    }
}
