<?php

declare(strict_types=1);

namespace App\Application\Event\File;

use App\Application\Utils\Wire\InputAssertUtils;

/**
 * Storage object cleanup effect: removes the object with the given storage key.
 */
final readonly class StoragePurgeEvent
{
    public function __construct(
        public string $storageKey,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): static
    {
        return new self(
            storageKey: InputAssertUtils::requiredString($data['storageKey'] ?? null, 'storageKey'),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'storageKey' => $this->storageKey,
        ];
    }
}
