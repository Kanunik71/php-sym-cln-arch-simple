<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Utils;

use App\Infrastructure\Persistence\Doctrine\DoctrineRetryKindEnum;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\DBAL\Exception\RetryableException;
use Doctrine\ORM\OptimisticLockException;
use Throwable;

/**
 * Classifies database errors that make the whole unit of work safe to retry
 * and computes the exponential retry delay.
 */
final class DoctrineRetryUtils
{
    /**
     * DBAL marks deadlocks, serialization failures and lock wait timeouts as
     * RetryableException. ORM OptimisticLockException with an entity means a
     * version conflict: it is not retried (see isOptimisticLockConflict()).
     * The commit-failed wrapper has no entity and is classified by its
     * previous exception.
     *
     * Lock wait timeout is separated from other conflicts: the transaction
     * has already waited for the full lock timeout, so it gets fewer attempts.
     */
    public static function classify(Throwable $exception): ?DoctrineRetryKindEnum
    {
        for ($current = $exception; $current !== null; $current = $current->getPrevious()) {
            if ($current instanceof LockWaitTimeoutException) {
                return DoctrineRetryKindEnum::LockWaitTimeout;
            }

            if ($current instanceof RetryableException) {
                return DoctrineRetryKindEnum::Conflict;
            }
        }

        return null;
    }

    /**
     * ORM throws OptimisticLockException with the entity on a version mismatch.
     * Such a conflict is surfaced to the use case immediately, never retried.
     */
    public static function isOptimisticLockConflict(Throwable $exception): bool
    {
        for ($current = $exception; $current !== null; $current = $current->getPrevious()) {
            if ($current instanceof OptimisticLockException && $current->getEntity() !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * Delay before the next attempt after the given 1-based attempt number:
     * min(maxDelayMs, baseDelayMs * multiplier^(attempt - 1)).
     */
    public static function delayMs(int $attempt, int $baseDelayMs, int $multiplier, int $maxDelayMs): int
    {
        $delay = $baseDelayMs;

        for ($index = 1; $index < $attempt && $delay < $maxDelayMs; ++$index) {
            $delay *= $multiplier;
        }

        return min($delay, $maxDelayMs);
    }
}
