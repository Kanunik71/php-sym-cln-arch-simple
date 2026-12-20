<?php

declare(strict_types=1);

namespace App\Application\Model\File\Read;

/**
 * Storage object facts returned by FileStorageInterface::stat().
 */
final readonly class StoredObjectModel
{
    public function __construct(
        public int $sizeBytes,
        public ?string $mimeType = null,
        public ?string $checksumSha256 = null,
    ) {
    }
}
