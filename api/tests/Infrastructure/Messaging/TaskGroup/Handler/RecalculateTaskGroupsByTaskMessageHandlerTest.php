<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Messaging\TaskGroup\Handler;

use App\Application\Cache\TaskGroup\TaskGroupSummaryCache;
use App\Application\Enum\TaskGroup\TaskGroupStatusEnum;
use App\Application\Event\TaskGroup\TaskGroupRecalculationByTaskRequestedEvent;
use App\Application\Model\TaskGroup\TaskGroupModel;
use App\Application\Port\Cache\CacheInterface;
use App\Application\Port\Mutex\MutexHandleInterface;
use App\Application\Port\TaskGroup\TaskGroupMutexInterface;
use App\Application\Port\TaskGroup\TaskGroupRepositoryInterface;
use App\Application\Port\Transaction\TransactionManagerInterface;
use App\Application\UseCase\TaskGroup\Action\TaskGroupRecalculationUseCase;
use App\Infrastructure\Messaging\TaskGroup\Handler\RecalculateTaskGroupsByTaskMessageHandler;
use DateTimeImmutable;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class RecalculateTaskGroupsByTaskMessageHandlerTest extends TestCase
{
    private const TASK_ID = 'task-1';

    private const ACCOUNT_ID = '01900000-0000-7000-8000-000000000001';

    public function testAcquiresLockByTaskIdAndDelegatesToService(): void
    {
        $repository = $this->createMock(TaskGroupRepositoryInterface::class);
        $repository
            ->expects($this->once())
            ->method('listByTaskId')
            ->with(self::TASK_ID, self::ACCOUNT_ID)
            ->willReturn([]);

        $lock = $this->createMock(TaskGroupMutexInterface::class);
        $lock
            ->expects($this->once())
            ->method('acquireByTaskId')
            ->with(self::TASK_ID)
            ->willReturn($this->createLockHandle());

        ($this->handler($repository, $lock))($this->event());
    }

    public function testDoesNotCallServiceWhenChannelIsLocked(): void
    {
        $repository = $this->createMock(TaskGroupRepositoryInterface::class);
        $repository->expects($this->never())->method('listByTaskId');

        $lock = $this->createMock(TaskGroupMutexInterface::class);
        $lock->method('acquireByTaskId')->willReturn(null);

        ($this->handler($repository, $lock))($this->event());
    }

    public function testPassesCallbackThatRefreshesLockToService(): void
    {
        $repository = $this->createMock(TaskGroupRepositoryInterface::class);
        $repository->method('listByTaskId')->willReturn([$this->taskGroup()]);
        $repository->method('listMembershipFactsByIds')->willReturn([]);

        $handle = $this->createLockHandle();
        $handle->expects($this->atLeastOnce())->method('refresh');

        $lock = $this->createMock(TaskGroupMutexInterface::class);
        $lock->method('acquireByTaskId')->willReturn($handle);

        ($this->handler($repository, $lock))($this->event());
    }

    public function testReleasesLockAfterRecalculation(): void
    {
        $repository = $this->createMock(TaskGroupRepositoryInterface::class);
        $repository->method('listByTaskId')->willReturn([]);

        $handle = $this->createLockHandle();
        $handle->expects($this->once())->method('release');

        $lock = $this->createMock(TaskGroupMutexInterface::class);
        $lock->method('acquireByTaskId')->willReturn($handle);

        ($this->handler($repository, $lock))($this->event());
    }

    public function testReleasesLockWhenServiceFails(): void
    {
        $repository = $this->createMock(TaskGroupRepositoryInterface::class);
        $repository->method('listByTaskId')->willThrowException(new RuntimeException('recalculation failed'));

        $handle = $this->createLockHandle();
        $handle->expects($this->once())->method('release');

        $lock = $this->createMock(TaskGroupMutexInterface::class);
        $lock->method('acquireByTaskId')->willReturn($handle);

        $this->expectException(RuntimeException::class);

        ($this->handler($repository, $lock))($this->event());
    }

    private function event(): TaskGroupRecalculationByTaskRequestedEvent
    {
        return new TaskGroupRecalculationByTaskRequestedEvent(taskId: self::TASK_ID, accountId: self::ACCOUNT_ID);
    }

    private function taskGroup(): TaskGroupModel
    {
        return new TaskGroupModel(
            id: 'group-1',
            accountId: self::ACCOUNT_ID,
            ownerId: 'owner-1',
            name: 'Release',
            status: TaskGroupStatusEnum::Initial,
            createdAt: new DateTimeImmutable(),
        );
    }

    private function handler(
        TaskGroupRepositoryInterface $repository,
        TaskGroupMutexInterface $lock,
    ): RecalculateTaskGroupsByTaskMessageHandler {
        $transactionManager = $this->createMock(TransactionManagerInterface::class);
        $transactionManager
            ->method('run')
            ->willReturnCallback(static fn (callable $operation): mixed => $operation());

        return new RecalculateTaskGroupsByTaskMessageHandler(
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
