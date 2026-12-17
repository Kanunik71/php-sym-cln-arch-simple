<?php

declare(strict_types=1);

namespace App\Application\Model\File;

/**
 * Result of comparing the file id set an aggregate had with the new set.
 */
final readonly class FileChangesModel
{
    /**
     * @param list<string> $newFileIds
     * @param list<string> $addedFileIds
     * @param list<string> $removedFileIds
     */
    public function __construct(
        public array $newFileIds,
        public array $addedFileIds,
        public array $removedFileIds,
    ) {
    }
}
