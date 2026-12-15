<?php

declare(strict_types=1);

namespace App\Application\Port\Outbox;

use App\Application\Model\Outbox\OutboxIntentModel;
use DateTimeImmutable;

/**
 * Durable log of post-commit effects (Messenger messages, object-storage purges).
 *
 * `add*` write rows inside the caller's transaction and never flush: the row is
 * committed atomically with the aggregate change. Delivery is owned by the
 * outbox relay worker, never by a repository or a use case.
 */
interface OutboxRepositoryInterface
{
    public function addMessage(object $message): void;

    public function addStoragePurge(string $storageKey): void;

    /**
     * Claims a batch of pending intents for delivery inside the current DB transaction.
     *
     * @return list<OutboxIntentModel>
     */
    public function claimBatch(
        DateTimeImmutable $now,
        int $limit,
        int $maxAttempts,
        DateTimeImmutable $failureAvailableAt,
    ): array;

    public function markProcessed(string $id): void;

    public function markFailed(string $id, string $error, DateTimeImmutable $availableAt): void;

    /** Deletes processed rows older than the given moment; returns the deleted count. */
    public function deleteProcessedBefore(DateTimeImmutable $before): int;
}
