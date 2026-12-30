<?php

declare(strict_types=1);

namespace App\Application\Utils\Retry;

use App\Application\Port\Transaction\TransactionConflictException;
use InvalidArgumentException;

/**
 * Retries a repeatable unit of work after an optimistic lock conflict.
 *
 * The transaction manager rolls back the transaction and recovers the
 * EntityManager before throwing TransactionConflictException, so a retry starts
 * from fresh database reads. The caller must therefore re-run its whole attempt
 * (prepare and transaction) on every call, not only the transactional closure.
 */
final class ConflictRetryUtils
{
    public const DEFAULT_RETRIES = 3;

    /**
     * Runs $operation and re-runs it after a TransactionConflictException up to
     * $retries additional times (total attempts = $retries + 1). The last
     * conflict is rethrown unchanged when all attempts are exhausted.
     *
     * @template T
     *
     * @param callable(): T $operation
     *
     * @return T
     */
    public static function run(callable $operation, int $retries = self::DEFAULT_RETRIES): mixed
    {
        if ($retries < 0) {
            throw new InvalidArgumentException('Retries must not be negative.');
        }

        $attempt = 0;

        while (true) {
            try {
                return $operation();
            } catch (TransactionConflictException $exception) {
                if ($attempt >= $retries) {
                    throw $exception;
                }

                ++$attempt;
            }
        }
    }
}
