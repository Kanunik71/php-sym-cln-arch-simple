<?php

declare(strict_types=1);

namespace App\Application\Model\File;

/**
 * Object-storage work left after the DB part of a file sync.
 * The caller applies it after the DB transaction commits.
 */
final readonly class FileStorageChangesModel
{
    /**
     * @param list<FileStorageMoveModel> $moves
     * @param list<string>               $deletions storage keys to delete
     */
    public function __construct(
        public array $moves = [],
        public array $deletions = [],
    ) {
    }
}
