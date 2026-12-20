<?php

declare(strict_types=1);

namespace App\Application\Port\File;

use App\Application\Model\File\Read\StoredObjectModel;

interface FileStorageInterface
{
    /** @param resource|string $contents */
    public function write(string $storageKey, mixed $contents): void;

    public function delete(string $storageKey): void;

    public function exists(string $storageKey): bool;

    /** @return resource */
    public function readStream(string $storageKey);

    /**
     * Object metadata; null when the object does not exist.
     */
    public function stat(string $storageKey): ?StoredObjectModel;

    /**
     * Moves an object to the target key. Idempotent for retries: a missing
     * source with an existing target is a no-op, both existing keeps target.
     */
    public function move(string $sourceKey, string $targetKey): void;
}
