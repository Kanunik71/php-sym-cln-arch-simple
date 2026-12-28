<?php

declare(strict_types=1);

namespace App\Application\Port\Auth;

use App\Application\Model\Auth\RefreshTokenModel;
use DateTimeImmutable;

interface RefreshTokenRepositoryInterface
{
    public function save(RefreshTokenModel $token): RefreshTokenModel;

    public function findByHash(string $tokenHash): ?RefreshTokenModel;

    public function revokeIfActive(string $id, DateTimeImmutable $now): bool;

    public function revokeFamily(string $familyId, DateTimeImmutable $now): void;

    public function revokeAllForUser(string $userId, DateTimeImmutable $now): void;

    public function deleteAllForUser(string $userId): void;

    public function deleteAllForAccount(string $accountId): void;

    public function deleteAllForUserAndAccount(string $userId, string $accountId): void;

    /**
     * Atomically deletes one batch of refresh tokens whose `expiresAt` or
     * `revokedAt` is before the threshold.
     *
     * @return int number of deleted rows
     */
    public function deleteExpiredBatchBefore(DateTimeImmutable $threshold, int $limit): int;

    /**
     * Deletes one batch of refresh tokens whose user row is missing.
     *
     * @return int number of deleted rows
     */
    public function deleteOrphanedBatch(int $limit): int;
}
