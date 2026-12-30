<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine;

use App\Application\Port\Transaction\TransactionConflictException;
use App\Application\Port\Transaction\TransactionManagerInterface;
use App\Infrastructure\Persistence\Doctrine\Utils\DoctrineRetryUtils;
use App\Shared\Utils\JitterUtils;
use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Psr\Log\LoggerInterface;
use ReflectionFunction;
use Throwable;

/**
 * Owns the unit of work: the outermost run() flushes and commits, an inner one
 * joins the active transaction.
 *
 * The outermost call retries the whole unit of work on retryable database
 * conflicts: deadlocks and serialization failures use the configured
 * attempts/delay policy, lock wait timeouts get fewer attempts. An optimistic
 * lock version conflict is not retried by this manager: it is rolled back and
 * surfaced as TransactionConflictException for the caller to handle. Before a
 * retry the transaction is rolled back and the EntityManager is recovered
 * (Doctrine closes it when flush fails).
 *
 * Repositories and link adapters only persist/remove and never flush (see
 * Doctrine*Repository, Doctrine*Link), so this is the single flush of a unit
 * of work — a write made outside run() is not persisted.
 */
final readonly class DoctrineTransactionManager implements TransactionManagerInterface
{
    public function __construct(
        private ResettableEntityManager $entityManager,
        private LoggerInterface $logger,
        private int $maxAttempts = 5,
        private int $baseDelayMs = 50,
        private int $multiplier = 2,
        private int $maxDelayMs = 500,
        private int $lockWaitMaxAttempts = 2,
    ) {
    }

    public function run(callable $operation): mixed
    {
        $connection = $this->entityManager->getConnection();

        if ($connection->isTransactionActive()) {
            return $operation();
        }

        for ($attempt = 1;; ++$attempt) {
            $connection->beginTransaction();

            try {
                $result = $operation();
                $this->entityManager->flush();
                $connection->commit();

                return $result;
            } catch (Throwable $exception) {
                $operationName = self::operationName($operation);
                $this->rollbackIfActive($connection, $operationName);
                $this->recoverEntityManager();

                $kind = DoctrineRetryUtils::classify($exception);
                if ($kind === null) {
                    if (DoctrineRetryUtils::isOptimisticLockConflict($exception)) {
                        throw new TransactionConflictException($exception);
                    }

                    throw $exception;
                }

                $maxAttempts = $kind->maxAttempts($this->maxAttempts, $this->lockWaitMaxAttempts);

                if ($attempt >= $maxAttempts) {
                    $this->logger->error('Transaction retries exhausted.', [
                        'event' => 'exhausted',
                        'kind' => $kind->value,
                        'attempt' => $attempt,
                        'max_attempts' => $maxAttempts,
                        'operation' => $operationName,
                        'exception_class' => $exception::class,
                        'sqlstate' => self::sqlState($exception),
                        'exception' => $exception,
                    ]);

                    throw $exception;
                }

                $delayMs = DoctrineRetryUtils::delayMs(
                    $attempt,
                    $this->baseDelayMs,
                    $this->multiplier,
                    $this->maxDelayMs,
                );

                $this->logger->warning('Transaction retry after a retryable database error.', [
                    'event' => 'retry',
                    'kind' => $kind->value,
                    'attempt' => $attempt,
                    'max_attempts' => $maxAttempts,
                    'delay_ms' => $delayMs,
                    'operation' => $operationName,
                    'exception_class' => $exception::class,
                    'sqlstate' => self::sqlState($exception),
                    'exception' => $exception,
                ]);

                JitterUtils::pause($delayMs);
            }
        }
    }

    public function isActive(): bool
    {
        return $this->entityManager->getConnection()->isTransactionActive();
    }

    /**
     * Never masks the original exception: a rollback failure is only logged.
     */
    private function rollbackIfActive(Connection $connection, string $operationName): void
    {
        if (!$connection->isTransactionActive()) {
            return;
        }

        try {
            $connection->rollBack();
        } catch (Throwable $exception) {
            $this->logger->error('Transaction rollback failed.', [
                'event' => 'rollback_failed',
                'operation' => $operationName,
                'exception_class' => $exception::class,
                'sqlstate' => self::sqlState($exception),
                'exception' => $exception,
            ]);
        }
    }

    private function recoverEntityManager(): void
    {
        if (!$this->entityManager->isOpen()) {
            $this->entityManager->reset();

            return;
        }

        $this->entityManager->clear();
    }

    private static function operationName(callable $operation): string
    {
        try {
            $reflection = new ReflectionFunction(Closure::fromCallable($operation));
        } catch (Throwable) {
            return 'callable';
        }

        $scope = $reflection->getClosureScopeClass();
        if ($scope !== null) {
            return $scope->getName();
        }

        $fileName = $reflection->getFileName();

        return $fileName !== false ? basename($fileName) : 'callable';
    }

    private static function sqlState(Throwable $exception): ?string
    {
        for ($current = $exception; $current !== null; $current = $current->getPrevious()) {
            if ($current instanceof DriverException) {
                try {
                    return $current->getSQLState();
                } catch (Throwable) {
                    return null;
                }
            }
        }

        return null;
    }
}
