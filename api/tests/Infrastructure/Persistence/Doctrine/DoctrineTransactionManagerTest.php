<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Persistence\Doctrine;

use App\Application\Enum\Task\TaskStatusEnum;
use App\Application\Model\Task\TaskModel;
use App\Application\Model\User\UserModel;
use App\Application\Port\Task\TaskLockInterface;
use App\Application\Port\Transaction\TransactionManagerInterface;
use App\Application\ValueObject\Common\EmailVo;
use App\Infrastructure\Persistence\Doctrine\DoctrineTransactionManager;
use App\Infrastructure\Persistence\Doctrine\ResettableEntityManager;
use App\Tests\DatabaseTestCase;
use App\Tests\Support\TestBed;
use App\Tests\Support\Tool\DeadlockBlockerProcess;
use App\Tests\Support\Trait\Common\DbLogCaptureTrait;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\Exception as DriverException;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\OptimisticLockException;
use Exception;
use Monolog\Level;
use Psr\Log\LoggerInterface;
use RuntimeException;

final class DoctrineTransactionManagerTest extends DatabaseTestCase
{
    use DbLogCaptureTrait;

    public function testCommitsAllWritesOfOneUnit(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $manager = $this->bed->get(TransactionManagerInterface::class);
        $tasks = $this->bed->taskRepository();
        $task = TaskModel::create($accountId, 'Mine', $user->getId());

        $manager->run(
            function () use ($tasks, $task): void {
                $tasks->save($task, users: []);
            },
        );

        $this->bed->clear();
        self::assertNotNull($this->bed->findTaskById($task->getId(), $accountId));
    }

    public function testRollsBackNestedWritesWhenTheOuterUnitFails(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $manager = $this->bed->get(TransactionManagerInterface::class);
        $tasks = $this->bed->taskRepository();
        $first = TaskModel::create($accountId, 'First', $user->getId());
        $second = TaskModel::create($accountId, 'Second', $user->getId());

        $caught = null;

        try {
            $manager->run(
                function () use ($manager, $tasks, $first, $second): void {
                    $tasks->save($first, users: []);

                    $manager->run(
                        function () use ($tasks, $second): void {
                            $tasks->save($second, users: []);
                        },
                    );

                    throw new RuntimeException('boom');
                },
            );
        } catch (RuntimeException $exception) {
            $caught = $exception;
        }

        self::assertSame('boom', $caught->getMessage());

        $this->bed->clear();
        self::assertNull($this->bed->findTaskById($first->getId(), $accountId));
        self::assertNull($this->bed->findTaskById($second->getId(), $accountId));
    }

    public function testRetriesOperationAfterRetryableException(): void
    {
        $manager = $this->bed->get(TransactionManagerInterface::class);
        $attempts = 0;
        $result = null;

        $handler = $this->withDbLogger(function () use ($manager, &$attempts, &$result): void {
            $result = $manager->run(function () use (&$attempts): string {
                ++$attempts;

                if ($attempts === 1) {
                    throw new DeadlockException($this->driverException(), null);
                }

                return 'done';
            });
        });

        self::assertSame('done', $result);
        self::assertSame(2, $attempts);
        self::assertFalse($this->connection()->isTransactionActive());

        $records = $handler->getRecords();
        self::assertCount(1, $records);
        self::assertSame(Level::Warning, $records[0]->level);
        self::assertSame('Transaction retry after a retryable database error.', $records[0]->message);
        self::assertSame('retry', $records[0]->context['event']);
        self::assertSame('conflict', $records[0]->context['kind']);
        self::assertSame(1, $records[0]->context['attempt']);
        self::assertSame(5, $records[0]->context['max_attempts']);
        self::assertSame(50, $records[0]->context['delay_ms']);
        self::assertSame(self::class, $records[0]->context['operation']);
        self::assertSame(DeadlockException::class, $records[0]->context['exception_class']);
        self::assertSame('40P01', $records[0]->context['sqlstate']);
    }

    public function testExhaustsRetriesAndRethrowsOriginalException(): void
    {
        $manager = $this->bed->get(TransactionManagerInterface::class);
        $attempts = 0;
        $deadlock = new DeadlockException($this->driverException(), null);
        $caught = null;

        $handler = $this->withDbLogger(function () use ($manager, &$attempts, $deadlock, &$caught): void {
            try {
                $manager->run(function () use (&$attempts, $deadlock): void {
                    ++$attempts;

                    throw $deadlock;
                });
            } catch (DeadlockException $exception) {
                $caught = $exception;
            }
        });

        self::assertSame($deadlock, $caught);
        self::assertSame(5, $attempts);
        self::assertFalse($this->connection()->isTransactionActive());
        self::assertTrue($this->entityManager()->isOpen());

        $records = $handler->getRecords();
        self::assertCount(5, $records);
        self::assertSame(
            [Level::Warning, Level::Warning, Level::Warning, Level::Warning, Level::Error],
            array_map(static fn ($record): Level => $record->level, $records),
        );
        self::assertSame(1, $records[0]->context['attempt']);
        self::assertSame(2, $records[1]->context['attempt']);
        self::assertSame(3, $records[2]->context['attempt']);
        self::assertSame(4, $records[3]->context['attempt']);
        self::assertSame('retry', $records[0]->context['event']);
        self::assertSame('exhausted', $records[4]->context['event']);
        self::assertSame('conflict', $records[4]->context['kind']);
        self::assertSame(5, $records[4]->context['attempt']);
        self::assertSame(5, $records[4]->context['max_attempts']);
        self::assertSame('40P01', $records[4]->context['sqlstate']);
    }

    public function testLimitsLockWaitTimeoutRetriesAndLogsKind(): void
    {
        $manager = $this->bed->get(TransactionManagerInterface::class);
        $attempts = 0;
        $lockWaitTimeout = new LockWaitTimeoutException($this->driverException('55P03'), null);
        $caught = null;

        $handler = $this->withDbLogger(function () use ($manager, &$attempts, $lockWaitTimeout, &$caught): void {
            try {
                $manager->run(function () use (&$attempts, $lockWaitTimeout): void {
                    ++$attempts;

                    throw $lockWaitTimeout;
                });
            } catch (LockWaitTimeoutException $exception) {
                $caught = $exception;
            }
        });

        self::assertSame($lockWaitTimeout, $caught);
        self::assertSame(2, $attempts);

        $records = $handler->getRecords();
        self::assertCount(2, $records);
        self::assertSame(Level::Warning, $records[0]->level);
        self::assertSame('retry', $records[0]->context['event']);
        self::assertSame('lock_wait_timeout', $records[0]->context['kind']);
        self::assertSame(1, $records[0]->context['attempt']);
        self::assertSame(2, $records[0]->context['max_attempts']);
        self::assertSame('55P03', $records[0]->context['sqlstate']);
        self::assertSame(Level::Error, $records[1]->level);
        self::assertSame('exhausted', $records[1]->context['event']);
        self::assertSame('lock_wait_timeout', $records[1]->context['kind']);
        self::assertSame(2, $records[1]->context['attempt']);
        self::assertSame(2, $records[1]->context['max_attempts']);
    }

    public function testDoesNotRetryConstraintViolationAndReopensEntityManager(): void
    {
        $user = $this->bed->seedDefaultUser();
        $manager = $this->bed->get(TransactionManagerInterface::class);
        $users = $this->bed->userRepository();
        $attempts = 0;
        $duplicate = UserModel::create(
            email: new EmailVo(TestBed::DEMO_EMAIL),
            passwordHash: 'hash',
        );
        $caught = null;

        try {
            $manager->run(function () use ($users, $duplicate, &$attempts): void {
                ++$attempts;
                $users->save($duplicate);
            });
        } catch (UniqueConstraintViolationException $exception) {
            $caught = $exception;
        }

        self::assertInstanceOf(UniqueConstraintViolationException::class, $caught);
        self::assertSame(1, $attempts);
        self::assertTrue($this->entityManager()->isOpen());
        self::assertNotNull($this->bed->findUserById($user->getId()));
    }

    public function testRecoversFromDeadlockOnLockSelect(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $first = $this->bed->createActiveTask($accountId, $user->getId(), name: 'First');
        $second = $this->bed->createActiveTask($accountId, $user->getId(), name: 'Second');
        $taskLock = $this->bed->get(TaskLockInterface::class);
        $manager = $this->bed->get(TransactionManagerInterface::class);
        $blocker = new DeadlockBlockerProcess($this->connection(), holdId: $second->id, waitId: $first->id);
        $attempts = 0;
        $signaled = false;

        try {
            $blocker->waitFor('LOCKED');

            $result = $manager->run(
                function () use ($taskLock, $first, $second, $blocker, $accountId, &$attempts, &$signaled): string {
                    ++$attempts;
                    $taskLock->lockForUpdateByIds([$first->id], $accountId);

                    if (!$signaled) {
                        $signaled = true;
                        $blocker->sendGo();
                    }

                    $taskLock->lockForUpdateByIds([$second->id], $accountId);

                    return 'done';
                },
            );

            $blocker->waitFor('DONE');
        } finally {
            $blocker->close();
        }

        self::assertSame('done', $result);
        self::assertSame(2, $attempts);
        self::assertFalse($this->connection()->isTransactionActive());
    }

    public function testRecoversFromDeadlockDuringFlush(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $first = $this->bed->createActiveTask($accountId, $user->getId(), name: 'First');
        $second = $this->bed->createTask($accountId, $user->getId(), name: 'Second', status: TaskStatusEnum::Initial);
        $activated = $second->activated(estimateTime: 30);
        $tasks = $this->bed->taskRepository();
        $taskLock = $this->bed->get(TaskLockInterface::class);
        $manager = $this->bed->get(TransactionManagerInterface::class);
        $blocker = new DeadlockBlockerProcess($this->connection(), holdId: $second->id, waitId: $first->id);
        $attempts = 0;
        $signaled = false;

        try {
            $blocker->waitFor('LOCKED');

            $manager->run(
                function () use ($tasks, $taskLock, $first, $activated, $blocker, $accountId, &$attempts, &$signaled): void {
                    ++$attempts;
                    $taskLock->lockForUpdateByIds([$first->id], $accountId);

                    if (!$signaled) {
                        $signaled = true;
                        $blocker->sendGo();
                    }

                    $tasks->save($activated);
                },
            );

            $blocker->waitFor('DONE');
        } finally {
            $blocker->close();
        }

        self::assertSame(2, $attempts);
        self::assertTrue($this->entityManager()->isOpen());
        $this->bed->clear();
        $saved = $this->bed->findTaskById($second->id, $accountId);
        self::assertNotNull($saved);
        self::assertSame(TaskStatusEnum::Active, $saved->getStatus());
    }

    public function testRetriesWrappedCommitFailureWithoutCallingRollback(): void
    {
        $commitFailure = new OptimisticLockException(
            'Commit failed',
            null,
            new DeadlockException($this->driverException(), null),
        );

        $commitCalls = 0;
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::exactly(2))->method('beginTransaction');
        $connection->method('isTransactionActive')->willReturn(false);
        $connection->expects(self::exactly(2))->method('commit')->willReturnCallback(
            function () use (&$commitCalls, $commitFailure): void {
                ++$commitCalls;

                if ($commitCalls === 1) {
                    throw $commitFailure;
                }
            },
        );
        $connection->expects(self::never())->method('rollBack');

        $wrapped = $this->createMock(EntityManagerInterface::class);
        $wrapped->method('getConnection')->willReturn($connection);
        $wrapped->method('isOpen')->willReturn(true);
        $wrapped->expects(self::once())->method('clear');
        $wrapped->expects(self::exactly(2))->method('flush');

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning');
        $logger->expects(self::never())->method('error');

        $manager = new DoctrineTransactionManager(
            new ResettableEntityManager($wrapped),
            $logger,
            maxAttempts: 2,
            baseDelayMs: 0,
            multiplier: 2,
            maxDelayMs: 0,
        );

        $result = $manager->run(static fn (): string => 'ok');

        self::assertSame('ok', $result);
        self::assertSame(2, $commitCalls);
    }

    public function testRollbackFailureDoesNotMaskOriginalException(): void
    {
        $deadlock = new DeadlockException($this->driverException(), null);

        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())->method('beginTransaction');
        $connection->method('isTransactionActive')->willReturnOnConsecutiveCalls(false, true);
        $connection->expects(self::once())->method('rollBack')->willThrowException(
            new RuntimeException('rollback failed'),
        );

        $wrapped = $this->createMock(EntityManagerInterface::class);
        $wrapped->method('getConnection')->willReturn($connection);
        $wrapped->method('isOpen')->willReturn(true);
        $wrapped->expects(self::once())->method('clear');
        $wrapped->expects(self::never())->method('flush');

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::exactly(2))->method('error');

        $manager = new DoctrineTransactionManager(
            new ResettableEntityManager($wrapped),
            $logger,
            maxAttempts: 1,
            baseDelayMs: 0,
            multiplier: 2,
            maxDelayMs: 0,
        );

        $caught = null;

        try {
            $manager->run(static function () use ($deadlock): void {
                throw $deadlock;
            });
        } catch (DeadlockException $exception) {
            $caught = $exception;
        }

        self::assertSame($deadlock, $caught);
    }

    private function connection(): Connection
    {
        return $this->entityManager()->getConnection();
    }

    private function entityManager(): EntityManagerInterface
    {
        return $this->bed->get(EntityManagerInterface::class);
    }

    private function driverException(string $sqlState = '40P01'): DriverException
    {
        return new class($sqlState) extends Exception implements DriverException {
            public function __construct(private readonly string $sqlState)
            {
                parent::__construct('driver error');
            }

            public function getSQLState(): string
            {
                return $this->sqlState;
            }
        };
    }
}
