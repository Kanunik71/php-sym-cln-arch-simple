<?php

declare(strict_types=1);

namespace App\Application\Model\Outbox;

use App\Application\Enum\Outbox\OutboxKindEnum;

/**
 * Pending unit-of-work effect read from the outbox by the relay worker.
 */
final readonly class OutboxIntentModel
{
    private function __construct(
        public string $id,
        public OutboxKindEnum $kind,
        public ?object $message,
        public ?string $storageKey,
        public int $attempts,
    ) {
    }

    public static function message(string $id, object $message, int $attempts): self
    {
        return new self($id, OutboxKindEnum::DispatchMessage, $message, null, $attempts);
    }

    public static function storagePurge(string $id, string $storageKey, int $attempts): self
    {
        return new self($id, OutboxKindEnum::StoragePurge, null, $storageKey, $attempts);
    }
}
