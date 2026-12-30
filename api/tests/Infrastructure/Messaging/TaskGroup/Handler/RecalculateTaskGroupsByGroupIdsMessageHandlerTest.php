<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Messaging\TaskGroup\Handler;

use App\Application\Cache\TaskGroup\TaskGroupSummaryCache;
use App\Application\Event\TaskGroup\TaskGroupRecalculationByGroupIdsRequestedEvent;
use App\Application\Port\Cache\CacheInterface;
use App\Application\Port\Mutex\MutexHandleInterface;
use App\Application\Port\TaskGroup\TaskGroupMutexInterface;
use App\Application\Port\TaskGroup\TaskGroupRepositoryInterface;
use App\Application\Port\Transaction\TransactionManagerInterface;
use App\Application\UseCase\TaskGroup\Action\TaskGroupRecalculationUseCase;
use App\Infrastructure\Messaging\TaskGroup\Handler\RecalculateTaskGroupsByGroupIdsMessageHandler;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class RecalculateTaskGroupsByGroupIdsMessageHandlerTest extends TestCase
{
    private const GROUP_IDS = ['group-1', 'group-2'];

    private const ACCOUNT_ID = '01900000-0000-7000-8000-000000000001';

    public function testAcquiresLockByGroupIdsAndDelegatesToService(): void
    {
        $repository = $this->createMock(TaskGroupRepositoryInterface::class);
        $repository
            ->expects($this->once())
            ->method('listByIds')
            ->with(self::GROUP_IDS, self::ACCOUNT_ID)
            ->willReturn([]);

        $lock = $this->createMock(TaskGroupMutexInterface::class);
        $lock
            ->expects($this->once())
            ->method('acquireByGroupIds')
            ->with(self::GROUP_IDS)
            ->willReturn($this->createLockHandle());

        ($this->handler($repository, $lock))($this->event());
    }

    public function testDoesNotCallServiceWhenChannelIsLocked(): void
    {
        $repository = $this->createMock(TaskGroupRepositoryInterface::class);
        $repository->expects($this->never())->method('listByIds');

        $lock = $this->createMock(TaskGroupMutexInterface::class);
        $lock->method('acquireByGroupIds')->willReturn(null);

        ($this->handler($repository, $lock))($this->event());
    }

    public function testPassesCallbackThatRefreshesLockToService(): void
    {
        $repository = $this->createMock(TaskGroupRepositoryInterface::class);
        $repository->method('listByIds')->willReturn([]);

        $handle = $this->createLockHandle();
        $handle->expects($this->atLeastOnce())->method('refresh');

        $lock = $this->createMock(TaskGroupMutexInterface::class);
        $lock->method('acquireByGroupIds')->willReturn($handle);

        ($this->handler($repository, $lock))($this->event());
    }

    public function testReleasesLockAfterRecalculation(): void
    {
        $repository = $this->createMock(TaskGroupRepositoryInterface::class);
        $repository->method('listByIds')->willReturn([]);

        $handle = $this->createLockHandle();
        $handle->expects($this->once())->method('release');

        $lock = $this->createMock(TaskGroupMutexInterface::class);
        $lock->method('acquireByGroupIds')->willReturn($handle);

        ($this->handler($repository, $lock))($this->event());
    }

    public function testReleasesLockWhenServiceFails(): void
    {
        $repository = $this->createMock(TaskGroupRepositoryInterface::class);
        $repository->method('listByIds')->willThrowException(new RuntimeException('recalculation failed'));

        $handle = $this->createLockHandle();
        $handle->expects($this->once())->method('release');

        $lock = $this->createMock(TaskGroupMutexInterface::class);
        $lock->method('acquireByGroupIds')->willReturn($handle);

        $this->expectException(RuntimeException::class);

        ($this->handler($repository, $lock))($this->event());
    }

    private function event(): TaskGroupRecalculationByGroupIdsRequestedEvent
    {
        return new TaskGroupRecalculationByGroupIdsRequestedEvent(taskGroupIds: self::GROUP_IDS, accountId: self::ACCOUNT_ID);
    }

    private function handler(
        TaskGroupRepositoryInterface $repository,
        TaskGroupMutexInterface $lock,
    ): RecalculateTaskGroupsByGroupIdsMessageHandler {
        $transactionManager = $this->createMock(TransactionManagerInterface::class);
        $transactionManager
            ->method('run')
            ->willReturnCallback(static fn (callable $operation): mixed => $operation());

        return new RecalculateTaskGroupsByGroupIdsMessageHandler(
            recalculationUseCase: new TaskGroupRecalculationUseCase(
                $repository,
                new TaskGroupSummaryCache($this->createMock(CacheInterface::class)),
                $transactionManager,
            ),
            taskGroupMutex: $lock,
        );
    }

    private function createLockHandle(): MutexHandleInterface&MockObject
    {
        return $this->createMock(MutexHandleInterface::class);
    }
}
