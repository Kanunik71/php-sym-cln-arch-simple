<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Persistence\Doctrine;

use App\Application\Port\Task\TaskLockInterface;
use App\Infrastructure\Persistence\Doctrine\Entity\TaskEntity;
use App\Infrastructure\Persistence\Doctrine\Utils\DoctrineUuidUtils;
use App\Shared\Utils\UidUtils;
use App\Tests\DatabaseTestCase;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;
use Throwable;

final class DoctrineLockUtilsTest extends DatabaseTestCase
{
    public function testKeyShareLockBlocksConcurrentUpdateLock(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $task = $this->bed->createActiveTask($accountId, $user->getId());
        $taskLock = $this->bed->get(TaskLockInterface::class);
        $other = $this->openOtherConnection();

        try {
            $other->beginTransaction();
            $this->lockRowOn($other, 'FOR UPDATE', $task->id);

            $this->assertLockTimesOut(
                fn () => $this->bed->run(function () use ($taskLock, $task, $accountId): void {
                    $this->setLockTimeout();
                    $taskLock->lockForKeyShareByIds([$task->id], $accountId);
                }),
            );
        } finally {
            $other->rollBack();
        }

        $locked = $this->bed->run(fn () => $taskLock->lockForKeyShareByIds([$task->id], $accountId));
        self::assertSame([$task->id], array_keys($locked));
        self::assertSame($task->id, $locked[$task->id]->id);
    }

    public function testLocksReturnMapKeyedByIdWithoutMissingIds(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $task = $this->bed->createActiveTask($accountId, $user->getId());
        $taskLock = $this->bed->get(TaskLockInterface::class);
        $missingId = UidUtils::nil();

        $lockedById = $this->bed->run(fn () => $taskLock->lockForUpdateByIds([$missingId, $task->id, $task->id], $accountId));
        self::assertSame([$task->id], array_keys($lockedById));

        $lockedReferencedById = $this->bed->run(
            fn () => $taskLock->lockForKeyShareByIds([$task->id, $missingId], $accountId),
        );
        self::assertSame([$task->id], array_keys($lockedReferencedById));
    }

    public function testLockOutsideTransactionIsRejected(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $task = $this->bed->createActiveTask($accountId, $user->getId());
        $taskLock = $this->bed->get(TaskLockInterface::class);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Row locks require an active transaction');

        $taskLock->lockForUpdateByIds([$task->id], $accountId);
    }

    public function testTaskUsersLockOutsideTransactionIsRejected(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $task = $this->bed->createActiveTask($accountId, $user->getId());
        $taskLock = $this->bed->get(TaskLockInterface::class);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Row locks require an active transaction');

        $taskLock->lockUsersForKeyShareByTaskIds([$task->id], $accountId);
    }

    public function testKeyShareLockAllowsNonKeyUpdateButBlocksUpdateLock(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $task = $this->bed->createActiveTask($accountId, $user->getId());
        $taskLock = $this->bed->get(TaskLockInterface::class);
        $connection = $this->connection();
        $platform = $connection->getDatabasePlatform();
        $other = $this->openOtherConnection();

        try {
            $other->beginTransaction();
            $this->lockRowOn($other, 'FOR KEY SHARE', $task->id);

            // A non-key UPDATE takes FOR NO KEY UPDATE and is compatible with FOR KEY SHARE.
            $this->bed->run(function () use ($connection, $platform, $task): void {
                $this->setLockTimeout($connection);
                $sql = strtr(
                    'UPDATE {table} SET {name} = :name WHERE {id} = :id',
                    [
                        '{table}' => TaskEntity::TABLE,
                        '{name}' => TaskEntity::COLUMN_NAME,
                        '{id}' => TaskEntity::COLUMN_ID,
                    ],
                );
                $connection->executeStatement(
                    $sql,
                    [
                        'name' => 'Updated under key share',
                        'id' => DoctrineUuidUtils::toDatabaseValue($task->id, $platform),
                    ],
                    [
                        'name' => ParameterType::STRING,
                        'id' => DoctrineUuidUtils::bindingType(),
                    ],
                );
            });

            $this->assertLockTimesOut(
                fn () => $this->bed->run(function () use ($taskLock, $task, $accountId): void {
                    $this->setLockTimeout();
                    $taskLock->lockForUpdateByIds([$task->id], $accountId);
                }),
            );
        } finally {
            $other->rollBack();
        }

        $this->bed->clear();
        self::assertSame('Updated under key share', $this->bed->findTaskById($task->id, $accountId)?->getName());
    }

    private function openOtherConnection(): Connection
    {
        return DriverManager::getConnection($this->connection()->getParams());
    }

    private function connection(): Connection
    {
        return $this->bed->get(EntityManagerInterface::class)->getConnection();
    }

    private function lockRowOn(Connection $connection, string $mode, string $taskId): void
    {
        $platform = $connection->getDatabasePlatform();
        $sql = strtr(
            'SELECT {id} FROM {table} WHERE {id} = :id {mode}',
            [
                '{id}' => TaskEntity::COLUMN_ID,
                '{table}' => TaskEntity::TABLE,
                '{mode}' => $mode,
            ],
        );

        $connection->fetchOne(
            $sql,
            ['id' => DoctrineUuidUtils::toDatabaseValue($taskId, $platform)],
            ['id' => DoctrineUuidUtils::bindingType()],
        );
    }

    private function setLockTimeout(?Connection $connection = null): void
    {
        ($connection ?? $this->connection())->executeStatement("SET LOCAL lock_timeout = '150ms'");
    }

    private function assertLockTimesOut(callable $callback): void
    {
        try {
            $callback();
            self::fail('Expected the lock to time out.');
        } catch (Throwable $exception) {
            if (!$exception instanceof DriverException || !str_contains($exception->getMessage(), 'lock timeout')) {
                self::fail(sprintf(
                    'Expected a lock timeout DriverException, got %s: %s',
                    $exception::class,
                    $exception->getMessage(),
                ));
            }
        }
    }
}
