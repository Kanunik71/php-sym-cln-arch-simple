<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Persistence\Doctrine;

use App\Infrastructure\Persistence\Doctrine\DoctrineRetryKindEnum;
use App\Infrastructure\Persistence\Doctrine\Utils\DoctrineRetryUtils;
use Doctrine\DBAL\Driver\Exception as DriverException;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\OptimisticLockException;
use Exception;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;

final class DoctrineRetryUtilsTest extends TestCase
{
    public function testDeadlockIsConflict(): void
    {
        self::assertSame(
            DoctrineRetryKindEnum::Conflict,
            DoctrineRetryUtils::classify(new DeadlockException($this->driverException(), null)),
        );
    }

    public function testLockWaitTimeoutIsSeparateKind(): void
    {
        self::assertSame(
            DoctrineRetryKindEnum::LockWaitTimeout,
            DoctrineRetryUtils::classify(new LockWaitTimeoutException($this->driverException('55P03'), null)),
        );
    }

    public function testOptimisticLockVersionMismatchIsNotRetryable(): void
    {
        $exception = OptimisticLockException::lockFailedVersionMismatch(new stdClass(), 1, 2);

        self::assertNull(DoctrineRetryUtils::classify($exception));
        self::assertTrue(DoctrineRetryUtils::isOptimisticLockConflict($exception));
    }

    public function testWrappedRetryableExceptionIsConflict(): void
    {
        $exception = new RuntimeException(
            'outer',
            previous: new DeadlockException($this->driverException(), null),
        );

        self::assertSame(DoctrineRetryKindEnum::Conflict, DoctrineRetryUtils::classify($exception));
    }

    public function testCommitFailedWithRetryablePreviousIsConflict(): void
    {
        $exception = new OptimisticLockException(
            'Commit failed',
            null,
            new DeadlockException($this->driverException(), null),
        );

        self::assertSame(DoctrineRetryKindEnum::Conflict, DoctrineRetryUtils::classify($exception));
    }

    public function testCommitFailedWithLockWaitPreviousIsLockWaitTimeout(): void
    {
        $exception = new OptimisticLockException(
            'Commit failed',
            null,
            new LockWaitTimeoutException($this->driverException('55P03'), null),
        );

        self::assertSame(DoctrineRetryKindEnum::LockWaitTimeout, DoctrineRetryUtils::classify($exception));
    }

    public function testConstraintViolationIsNotRetryable(): void
    {
        self::assertNull(DoctrineRetryUtils::classify(
            new UniqueConstraintViolationException($this->driverException(), null),
        ));
    }

    public function testCommitFailedWithNonRetryablePreviousIsNotRetryable(): void
    {
        $exception = new OptimisticLockException(
            'Commit failed',
            null,
            new UniqueConstraintViolationException($this->driverException(), null),
        );

        self::assertNull(DoctrineRetryUtils::classify($exception));
    }

    public function testNotVersionedOptimisticLockIsNotRetryable(): void
    {
        $exception = OptimisticLockException::notVersioned('Entity');

        self::assertNull(DoctrineRetryUtils::classify($exception));
        self::assertFalse(DoctrineRetryUtils::isOptimisticLockConflict($exception));
    }

    public function testArbitraryExceptionIsNotRetryable(): void
    {
        self::assertNull(DoctrineRetryUtils::classify(new RuntimeException('boom')));
    }

    public function testMaxAttemptsDependsOnKind(): void
    {
        self::assertSame(5, DoctrineRetryKindEnum::Conflict->maxAttempts(5, 2));
        self::assertSame(2, DoctrineRetryKindEnum::LockWaitTimeout->maxAttempts(5, 2));
        self::assertSame(1, DoctrineRetryKindEnum::LockWaitTimeout->maxAttempts(5, 1));
        self::assertSame(5, DoctrineRetryKindEnum::LockWaitTimeout->maxAttempts(5, 10));
    }

    public function testDelayGrowsExponentiallyAndIsCapped(): void
    {
        self::assertSame(50, DoctrineRetryUtils::delayMs(1, 50, 2, 500));
        self::assertSame(100, DoctrineRetryUtils::delayMs(2, 50, 2, 500));
        self::assertSame(200, DoctrineRetryUtils::delayMs(3, 50, 2, 500));
        self::assertSame(400, DoctrineRetryUtils::delayMs(4, 50, 2, 500));
        self::assertSame(500, DoctrineRetryUtils::delayMs(5, 50, 2, 500));
        self::assertSame(500, DoctrineRetryUtils::delayMs(100, 50, 2, 500));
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
