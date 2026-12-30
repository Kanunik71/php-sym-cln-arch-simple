<?php

declare(strict_types=1);

namespace App\Infrastructure\Mutex;

use App\Application\Port\Mutex\MutexHandleInterface;
use Symfony\Component\Lock\LockInterface as SymfonyLock;

final readonly class SymfonyMutexHandle implements MutexHandleInterface
{
    public function __construct(
        private SymfonyLock $lock,
    ) {
    }

    public function refresh(): void
    {
        $this->lock->refresh();
    }

    public function release(): void
    {
        $this->lock->release();
    }
}
