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

    /** @param list<object> $messages */
    public function addMessages(array $messages): void;

    public function addStoragePurge(string $storageKey): void;

    /** @param list<string> $storageKeys */
    public function addStoragePurges(array $storageKeys): void;

    /**
     * Leases a batch of pending intents for delivery outside the transaction.
     *
     * The claim increments `attempts` and sets `claimed_until`; each returned
     * intent carries `attempts` after the increment. Callers deliver outside a
     * transaction and then report the outcome with `markProcessed` / `markFailed`,
     * passing the same lease value. Rows whose lease expired are claimed again by
     * another pass. Intents whose payload cannot be decoded are marked failed by
     * the repository and omitted from the result.
     *
     * @return list<OutboxIntentModel>
     */
    public function claimBatch(
        DateTimeImmutable $now,
        DateTimeImmutable $leaseUntil,
        int $limit,
        int $maxAttempts,
        DateTimeImmutable $failureAvailableAt,
    ): array;

    /**
     * Marks the intent processed; no-op when the lease was lost to another pass.
     */
    public function markProcessed(string $id, DateTimeImmutable $claimedUntil): void;

    /**
     * Releases the lease for a retry; no-op when the lease was lost.
     */
    public function markFailed(
        string $id,
        string $error,
        DateTimeImmutable $availableAt,
        DateTimeImmutable $claimedUntil,
    ): void;

    /** Deletes up to `limit` processed rows older than the given moment; returns the deleted count. */
    public function deleteProcessedBefore(DateTimeImmutable $before, int $limit): int;
}
