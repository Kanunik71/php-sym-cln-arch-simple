<?php

declare(strict_types=1);

namespace App\Application\Port\Outbox;

use App\Application\Enum\Outbox\OutboxTypeEnum;
use App\Application\Model\Outbox\OutboxClaimModel;
use DateTimeImmutable;

/**
 * Worker-facing port of the transactional outbox.
 *
 * The relay claims a batch with a lease and a fencing token (`claimToken`),
 * delivers outside any DB transaction and reports the outcome in a short
 * transaction. Every outcome mark is conditional on the token, so a worker
 * whose lease expired cannot overwrite a foreign claim.
 */
interface OutboxRelayRepositoryInterface
{
    /**
     * Leases a batch of pending intents and increments their `attempts`.
     * Rows whose payload cannot be decoded are not special here: the payload
     * is returned as-is and decoding happens on delivery.
     */
    public function claimBatch(
        DateTimeImmutable $now,
        DateTimeImmutable $leaseUntil,
        int $limit,
        int $maxAttempts,
    ): OutboxClaimModel;

    /**
     * Marks pending intents whose `type` is not among `$supportedTypes` as
     * terminally failed (`failed_at`). Rows with an active lease
     * (`claimed_until > $now`) are not touched.
     *
     * @param list<OutboxTypeEnum> $supportedTypes
     */
    public function markUnsupportedDead(DateTimeImmutable $now, array $supportedTypes): int;

    /**
     * Marks pending intents that exhausted `$maxAttempts` as terminally failed.
     * Rows with an active lease (`claimed_until > $now`) are not touched.
     */
    public function markExhaustedDead(DateTimeImmutable $now, int $maxAttempts): int;

    /**
     * Marks the intent processed; no-op when the token does not match.
     */
    public function markProcessed(string $id, string $claimToken): void;

    /**
     * Releases the lease for a retry; no-op when the token does not match.
     */
    public function markFailed(
        string $id,
        string $error,
        DateTimeImmutable $availableAt,
        string $claimToken,
    ): void;

    /**
     * Marks the intent terminally failed; no-op when the token does not match.
     */
    public function markDead(string $id, string $error, string $claimToken): void;

    /**
     * Deletes processed rows older than `$processedBefore` and terminally failed
     * rows older than `$deadBefore`, up to `$limit` rows in total; returns the
     * deleted count.
     */
    public function deleteFinishedBefore(
        DateTimeImmutable $processedBefore,
        DateTimeImmutable $deadBefore,
        int $limit,
    ): int;
}
