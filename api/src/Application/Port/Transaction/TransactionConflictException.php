<?php

declare(strict_types=1);

namespace App\Application\Port\Transaction;

use RuntimeException;
use Throwable;

/**
 * The unit of work was rolled back because the row was changed concurrently
 * (optimistic version mismatch). The transaction manager does not retry it:
 * the use case decides whether to re-run the whole attempt or to surface the
 * conflict to the caller.
 */
final class TransactionConflictException extends RuntimeException
{
    public function __construct(?Throwable $previous = null)
    {
        parent::__construct('Transaction conflict: the row was modified by another transaction.', 0, $previous);
    }
}
