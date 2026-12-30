<?php

declare(strict_types=1);

namespace App\Tests\Application\Utils\Retry;

use App\Application\Port\Transaction\TransactionConflictException;
use App\Application\Utils\Retry\ConflictRetryUtils;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ConflictRetryUtilsTest extends TestCase
{
    public function testReturnsResultWithoutRetryWhenNoConflict(): void
    {
        $attempts = 0;

        $result = ConflictRetryUtils::run(static function () use (&$attempts): string {
            ++$attempts;

            return 'done';
        });

        self::assertSame('done', $result);
        self::assertSame(1, $attempts);
    }

    public function testRetriesAfterConflictAndReturnsResult(): void
    {
        $attempts = 0;

        $result = ConflictRetryUtils::run(
            static function () use (&$attempts): string {
                ++$attempts;

                if ($attempts < 4) {
                    throw new TransactionConflictException();
                }

                return 'done';
            },
            retries: 3,
        );

        self::assertSame('done', $result);
        self::assertSame(4, $attempts);
    }

    public function testRethrowsConflictWhenRetriesAreExhausted(): void
    {
        $attempts = 0;
        $conflict = new TransactionConflictException();
        $caught = null;

        try {
            ConflictRetryUtils::run(
                static function () use (&$attempts, $conflict): never {
                    ++$attempts;

                    throw $conflict;
                },
                retries: 3,
            );
        } catch (TransactionConflictException $exception) {
            $caught = $exception;
        }

        self::assertSame($conflict, $caught);
        self::assertSame(4, $attempts);
    }

    public function testUsesDefaultRetries(): void
    {
        $attempts = 0;
        $caught = null;

        try {
            ConflictRetryUtils::run(
                static function () use (&$attempts): never {
                    ++$attempts;

                    throw new TransactionConflictException();
                },
            );
        } catch (TransactionConflictException $exception) {
            $caught = $exception;
        }

        self::assertInstanceOf(TransactionConflictException::class, $caught);
        self::assertSame(ConflictRetryUtils::DEFAULT_RETRIES + 1, $attempts);
    }

    public function testZeroRetriesRunsSingleAttempt(): void
    {
        $attempts = 0;
        $caught = null;

        try {
            ConflictRetryUtils::run(
                static function () use (&$attempts): void {
                    ++$attempts;

                    throw new TransactionConflictException();
                },
                retries: 0,
            );
        } catch (TransactionConflictException $exception) {
            $caught = $exception;
        }

        self::assertInstanceOf(TransactionConflictException::class, $caught);
        self::assertSame(1, $attempts);
    }

    public function testDoesNotRetryOtherExceptions(): void
    {
        $attempts = 0;
        $failure = new RuntimeException('boom');
        $caught = null;

        try {
            ConflictRetryUtils::run(
                static function () use (&$attempts, $failure): never {
                    ++$attempts;

                    throw $failure;
                },
                retries: 3,
            );
        } catch (RuntimeException $exception) {
            $caught = $exception;
        }

        self::assertSame($failure, $caught);
        self::assertSame(1, $attempts);
    }

    public function testRejectsNegativeRetries(): void
    {
        $this->expectException(InvalidArgumentException::class);

        ConflictRetryUtils::run(static fn (): string => 'done', retries: -1);
    }
}
