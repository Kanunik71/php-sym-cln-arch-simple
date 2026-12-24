<?php

declare(strict_types=1);

namespace App\Application\Event\File;

use App\Application\Utils\Wire\InputAssertUtils;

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

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): static
    {
        return new self(
            fileId: InputAssertUtils::requiredString($data['fileId'] ?? null, 'fileId'),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'fileId' => $this->fileId,
        ];
    }
}
