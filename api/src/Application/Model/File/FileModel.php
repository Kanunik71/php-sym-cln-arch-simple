<?php

declare(strict_types=1);

namespace App\Application\Model\File;

use App\Application\Exception\ValidationException;
use App\Application\Model\Common\IdentifiableInterface;
use App\Application\Utils\Wire\StringAssertUtils;
use App\Shared\Utils\UidUtils;
use DateTimeImmutable;

/**
 * Persistence model - mirrors files table columns (scalars only).
 * A file is an owner-scoped object storage reference; aggregate links live in
 * their own tables and are not part of this model.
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
        public string $ownerId,
        string $originalName,
        string $mimeType,
        int $sizeBytes,
        string $storageKey,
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

    public static function create(
        string $ownerId,
        string $originalName,
        string $mimeType,
        int $sizeBytes,
        ?string $id = null,
    ): self {
        $id ??= UidUtils::generateString();
        $now = new DateTimeImmutable();

        return new self(
            id: $id,
            ownerId: $ownerId,
            originalName: $originalName,
            mimeType: $mimeType,
            sizeBytes: $sizeBytes,
            storageKey: self::storageKey($id),
            createdAt: $now,
            updatedAt: $now,
        );
    }

    /**
     * Storage key is immutable: links only change which aggregates point to the DB row.
     */
    public static function storageKey(string $id): string
    {
        return 'files/'.$id;
    }

    private static function assertPositiveSize(int $sizeBytes): int
    {
        if ($sizeBytes <= 0) {
            throw new ValidationException('File size must be positive.');
        }

        return $sizeBytes;
    }
}
