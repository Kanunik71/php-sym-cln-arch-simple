<?php

declare(strict_types=1);

namespace App\Application\Port;

interface TransactionManagerInterface
{
    /**
     * Runs $operation inside a single DB transaction (all-or-nothing).
     *
     * The outermost call flushes once before commit; a nested call joins the
     * active transaction instead of starting a new one. Repositories persist
     * only and never flush inside a transaction, so the use case owns the
     * single flush of its unit of work.
     *
     * @template T
     *
     * @param callable(): T $operation
     *
     * @return T
     */
    public function run(callable $operation): mixed;
}
