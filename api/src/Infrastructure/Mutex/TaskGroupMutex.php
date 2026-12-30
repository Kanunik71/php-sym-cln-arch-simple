<?php

declare(strict_types=1);

namespace App\Infrastructure\Mutex;

use App\Application\Port\Mutex\MutexHandleInterface;
use App\Application\Port\TaskGroup\TaskGroupMutexInterface;
use App\Shared\Utils\CacheKeyUtils;
use Symfony\Component\Lock\LockFactory;

/**
 * TaskGroup recalculation mutex built on symfony/lock.
 *
 * The mutex resource is a key in the shared store: `task_group_recalc.task.{taskId}`
 * or `task_group_recalc.groups.{sha256(sorted ids)}`.
 */
final readonly class TaskGroupMutex implements TaskGroupMutexInterface
{
    /**
     * The mutex is extended by the handler before each recalculation batch.
     */
    private const MUTEX_TTL_SECONDS = 120;

    public function __construct(
        private LockFactory $lockFactory,
    ) {
    }

    public function acquireByTaskId(string $taskId): ?MutexHandleInterface
    {
        return $this->acquire(sprintf('task_group_recalc.task.%s', $taskId));
    }

    public function acquireByGroupIds(array $taskGroupIds): ?MutexHandleInterface
    {
        if ($taskGroupIds === []) {
            return null;
        }

        return $this->acquire(sprintf(
            'task_group_recalc.groups.%s',
            CacheKeyUtils::fingerprintIds($taskGroupIds),
        ));
    }

    private function acquire(string $resource): ?MutexHandleInterface
    {
        $lock = $this->lockFactory->createLock(
            resource: $resource,
            ttl: self::MUTEX_TTL_SECONDS,
            autoRelease: false,
        );

        if (!$lock->acquire(blocking: false)) {
            return null;
        }

        return new SymfonyMutexHandle($lock);
    }
}
