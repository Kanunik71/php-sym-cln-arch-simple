<?php

declare(strict_types=1);

namespace App\Application\Model\File;

use App\Application\Enum\File\FileStatusEnum;
use App\Application\Exception\ValidationException;
use App\Application\Model\Common\IdentifiableInterface;
use App\Application\Utils\Wire\StringAssertUtils;
use App\Shared\Utils\UidUtils;
use DateTimeImmutable;

/**
 * Persistence model - mirrors files table columns (scalars only).
 *
 * accountId = null marks a global user file (avatar) available from any account.
 */
final readonly class FileModel implements IdentifiableInterface
{
    /** Persisted column max length (files.original_name). */
    public const ORIGINAL_NAME_MAX_LENGTH = 255;

    /** Persisted column max length (files.mime_type). */
    public const MIME_TYPE_MAX_LENGTH = 127;

    /** Persisted column max length (files.storage_key). */
    public const STORAGE_KEY_MAX_LENGTH = 512;

    public string $originalName;
    public string $mimeType;
    public int $sizeBytes;
    public string $storageKey;

    public function __construct(
        public string $id,
        public ?string $accountId,
        public string $ownerId,
        string $originalName,
        string $mimeType,
        int $sizeBytes,
        string $storageKey,
        public FileStatusEnum $status,
        public DateTimeImmutable $createdAt,
        public DateTimeImmutable $updatedAt,
    ) {
        $this->originalName = StringAssertUtils::notBlankMaxLength(
            $originalName,
            self::ORIGINAL_NAME_MAX_LENGTH,
            'File original name',
        );
        $this->mimeType = StringAssertUtils::notBlankMaxLength(
            $mimeType,
            self::MIME_TYPE_MAX_LENGTH,
            'File mime type',
        );
        $this->sizeBytes = self::assertPositiveSize($sizeBytes);
        $this->storageKey = StringAssertUtils::notBlankMaxLength(
            $storageKey,
            self::STORAGE_KEY_MAX_LENGTH,
            'File storage key',
        );
    }

    public function getId(): string
    {
        return $this->id;
    }

    public static function createTemporary(
        string $ownerId,
        string $originalName,
        string $mimeType,
        int $sizeBytes,
        ?string $accountId = null,
        ?string $id = null,
    ): self {
        $id ??= UidUtils::generateString();
        $now = new DateTimeImmutable();

        return new self(
            id: $id,
            accountId: $accountId,
            ownerId: $ownerId,
            originalName: $originalName,
            mimeType: $mimeType,
            sizeBytes: $sizeBytes,
            storageKey: self::storageKey($id),
            status: FileStatusEnum::Temporary,
            createdAt: $now,
            updatedAt: $now,
        );
    }

    /**
     * Storage key is immutable: promotion changes only the DB status, the object
     * never moves between prefixes.
     */
    public static function storageKey(string $id): string
    {
        return 'files/'.$id;
    }

    public function isTemporary(): bool
    {
        return $this->status === FileStatusEnum::Temporary;
    }

    public function isGlobal(): bool
    {
        return $this->accountId === null;
    }

    public function promotedToPermanent(): self
    {
        if ($this->status === FileStatusEnum::Permanent) {
            return $this;
        }

        return new self(
            id: $this->id,
            accountId: $this->accountId,
            ownerId: $this->ownerId,
            originalName: $this->originalName,
            mimeType: $this->mimeType,
            sizeBytes: $this->sizeBytes,
            storageKey: $this->storageKey,
            status: FileStatusEnum::Permanent,
            createdAt: $this->createdAt,
            updatedAt: new DateTimeImmutable(),
        );
    }

    /**
     * Makes the file a global user file (avatar): Permanent, no account scope.
     */
    public function asGlobalPermanent(): self
    {
        return new self(
            id: $this->id,
            accountId: null,
            ownerId: $this->ownerId,
            originalName: $this->originalName,
            mimeType: $this->mimeType,
            sizeBytes: $this->sizeBytes,
            storageKey: $this->storageKey,
            status: FileStatusEnum::Permanent,
            createdAt: $this->createdAt,
            updatedAt: new DateTimeImmutable(),
        );
    }

    private static function assertPositiveSize(int $sizeBytes): int
    {
        if ($sizeBytes <= 0) {
            throw new ValidationException('File size must be positive.');
        }

        return $sizeBytes;
    }
}
