<?php

declare(strict_types=1);

namespace App\Application\Port\Mutex;

/**
 * A held mutex handle. Only its owner can release it.
 */
interface MutexHandleInterface
{
    /**
     * Extends the mutex so a long-running operation does not lose it.
     */
    public function refresh(): void;

    /**
     * Releases the mutex. Safe to call in finally.
     */
    public function release(): void;
}
