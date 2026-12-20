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
 *
 * The session id becomes the file id after confirmation: staging object lives
 * at tmp/{id}, the confirmed file at files/{id}.
 */
final readonly class FileUploadModel
{
    public const STAGING_PREFIX = 'tmp/';

    public string $originalName;
    public string $mimeType;
    public ?string $checksumSha256;
    public string $stagingKey;

    public function __construct(
        public string $id,
        public string $ownerId,
        string $originalName,
        string $mimeType,
        public int $sizeBytes,
        ?string $checksumSha256,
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

        if ($checksumSha256 !== null && preg_match('/^[0-9a-f]{64}$/', $checksumSha256) !== 1) {
            throw new ValidationException('Upload checksum must be a 64-character lowercase hex string.');
        }

        $this->checksumSha256 = $checksumSha256;
    }

    public static function createPending(
        string $ownerId,
        string $originalName,
        string $mimeType,
        int $sizeBytes,
        ?string $checksumSha256,
        DateTimeImmutable $expiresAt,
    ): self {
        $id = UidUtils::generateString();
        $now = new DateTimeImmutable();

        return new self(
            id: $id,
            ownerId: $ownerId,
            originalName: $originalName,
            mimeType: $mimeType,
            sizeBytes: $sizeBytes,
            checksumSha256: $checksumSha256,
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
            ownerId: $this->ownerId,
            originalName: $this->originalName,
            mimeType: $this->mimeType,
            sizeBytes: $this->sizeBytes,
            checksumSha256: $this->checksumSha256,
            stagingKey: $this->stagingKey,
            status: $status,
            expiresAt: $this->expiresAt,
            createdAt: $this->createdAt,
            updatedAt: new DateTimeImmutable(),
        );
    }
}
