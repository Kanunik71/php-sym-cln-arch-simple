<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Mutex;

use App\Application\Port\Mutex\MutexHandleInterface;
use App\Application\Port\TaskGroup\TaskGroupMutexInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class TaskGroupMutexTest extends KernelTestCase
{
    public function testSecondAcquireOfSameTaskIsBlocked(): void
    {
        $mutex = $this->mutex();

        $handle = $mutex->acquireByTaskId('task-1');
        $this->assertNotNull($handle);

        $this->assertTrue($this->isBusy(fn (): ?MutexHandleInterface => $mutex->acquireByTaskId('task-1')));

        $handle->release();
    }

    public function testMutexIsReleasedAfterHandleRelease(): void
    {
        $mutex = $this->mutex();

        $handle = $mutex->acquireByTaskId('task-1');
        $this->assertNotNull($handle);

        $handle->release();

        $this->assertFalse($this->isBusy(fn (): ?MutexHandleInterface => $mutex->acquireByTaskId('task-1')));
    }

    public function testGroupScopeIgnoresOrderAndDuplicates(): void
    {
        $mutex = $this->mutex();

        $handle = $mutex->acquireByGroupIds(['group-1', 'group-2']);
        $this->assertNotNull($handle);

        $this->assertTrue(
            $this->isBusy(fn (): ?MutexHandleInterface => $mutex->acquireByGroupIds(['group-2', 'group-1', 'group-1'])),
        );

        $handle->release();
    }

    public function testTaskAndGroupChannelsAreIndependent(): void
    {
        $mutex = $this->mutex();

        $taskHandle = $mutex->acquireByTaskId('task-1');
        $groupHandle = $mutex->acquireByGroupIds(['group-1']);

        $this->assertNotNull($taskHandle);
        $this->assertNotNull($groupHandle);

        $taskHandle->release();
        $groupHandle->release();
    }

    public function testEmptyGroupIdsAreNotLocked(): void
    {
        $this->assertNull($this->mutex()->acquireByGroupIds([]));
    }

    public function testRefreshKeepsMutexOwned(): void
    {
        $mutex = $this->mutex();

        $handle = $mutex->acquireByTaskId('task-1');
        $this->assertNotNull($handle);

        $handle->refresh();

        $this->assertTrue($this->isBusy(fn (): ?MutexHandleInterface => $mutex->acquireByTaskId('task-1')));

        $handle->release();
    }

    /**
     * true — the channel is busy (the second acquire failed).
     *
     * @param callable(): ?MutexHandleInterface $acquire
     */
    private function isBusy(callable $acquire): bool
    {
        $handle = $acquire();

        if ($handle === null) {
            return true;
        }

        $handle->release();

        return false;
    }

    private function mutex(): TaskGroupMutexInterface
    {
        $mutex = static::getContainer()->get(TaskGroupMutexInterface::class);
        self::assertInstanceOf(TaskGroupMutexInterface::class, $mutex);

        return $mutex;
    }
}
