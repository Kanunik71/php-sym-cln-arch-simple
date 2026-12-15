<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine;

use App\Application\Port\TransactionManagerInterface;
use Doctrine\ORM\EntityManagerInterface;
use Throwable;

/**
 * Owns the unit of work: the outermost run() flushes and commits, an inner one
 * joins the active transaction.
 *
 * Repositories and link adapters only persist/remove and never flush (see
 * Doctrine*Repository, Doctrine*Link), so this is the single flush of a unit
 * of work — a write made outside run() is not persisted.
 */
final readonly class DoctrineTransactionManager implements TransactionManagerInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function run(callable $operation): mixed
    {
        $connection = $this->entityManager->getConnection();

        if ($connection->isTransactionActive()) {
            return $operation();
        }

        $connection->beginTransaction();

        try {
            $result = $operation();
            $this->entityManager->flush();
            $connection->commit();

            return $result;
        } catch (Throwable $exception) {
            $connection->rollBack();
            $this->entityManager->clear();

            throw $exception;
        }
    }

    public function isActive(): bool
    {
        return $this->entityManager->getConnection()->isTransactionActive();
    }
}
