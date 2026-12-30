<?php

declare(strict_types=1);

namespace App\Application\Port\Transaction;

interface TransactionManagerInterface
{
    /**
     * Runs $operation inside a single DB transaction (all-or-nothing).
     *
     * The outermost call flushes once before commit; a nested call joins the
     * active transaction instead of starting a new one. Repositories only
     * persist/remove and never flush, so this method is the single flush of
     * the unit of work — a write made outside run() is not persisted.
     *
     * The outermost call may be re-executed from scratch when the database
     * rejects the transaction with a retryable conflict (deadlock,
     * serialization failure, lock wait timeout): the transaction is rolled
     * back and $operation runs again. Nested calls are retried only as part of
     * the outer unit. Therefore $operation must be repeatable: only DB
     * mutations and outbox intents; external side effects (storage, messenger,
     * cache, HTTP) and state captured from outside that survives rollback must
     * stay outside run().
     *
     * An optimistic lock version conflict is not retried by the manager: the
     * transaction is rolled back, TransactionConflictException is thrown
     * immediately, and the caller may re-run the whole attempt from scratch.
     *
     * @template T
     *
     * @param callable(): T $operation
     *
     * @return T
     */
    public function run(callable $operation): mixed;

    /** Whether a transaction is currently open (outermost or nested). */
    public function isActive(): bool;
}
