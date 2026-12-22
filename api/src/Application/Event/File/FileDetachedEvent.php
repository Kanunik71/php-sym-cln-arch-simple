<?php

declare(strict_types=1);

namespace App\Application\Event\File;

/**
 * The file was detached from an aggregate; a worker checks whether it is still
 * referenced and deletes the DB row + queues the storage purge when orphaned.
 */
final readonly class FileDetachedEvent
{
    public function __construct(
        public string $fileId,
    ) {
    }
}
