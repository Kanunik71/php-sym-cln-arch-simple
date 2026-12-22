<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine;

/**
 * Kind of a retryable database conflict and its retry limit policy.
 */
enum DoctrineRetryKindEnum: string
{
    case Conflict = 'conflict';
    case LockWaitTimeout = 'lock_wait_timeout';

    public function maxAttempts(int $defaultMaxAttempts, int $lockWaitMaxAttempts): int
    {
        return match ($this) {
            self::Conflict => $defaultMaxAttempts,
            self::LockWaitTimeout => min($defaultMaxAttempts, $lockWaitMaxAttempts),
        };
    }
}
