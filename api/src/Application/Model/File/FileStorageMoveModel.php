<?php

declare(strict_types=1);

namespace App\Application\Model\File;

/**
 * Pending object-storage move: the row is already permanent, the file is not.
 * The caller applies it after the DB transaction commits.
 */
final readonly class FileStorageMoveModel
{
    public function __construct(
        public string $fromKey,
        public string $toKey,
    ) {
    }
}
