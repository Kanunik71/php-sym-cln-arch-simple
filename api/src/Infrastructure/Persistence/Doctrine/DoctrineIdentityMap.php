<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine;

use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Drops a managed instance from the identity map.
 *
 * Needed after an out-of-band write (raw link-table SQL) so that the next read
 * in the same unit of work is hydrated from the database, not from the stale
 * entity already tracked by the EntityManager.
 */
final readonly class DoctrineIdentityMap
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /** @param class-string $entityClass */
    public function forget(string $entityClass, string $id): void
    {
        $entity = $this->entityManager->find($entityClass, Uuid::fromString($id));

        if ($entity !== null) {
            $this->entityManager->detach($entity);
        }
    }
}
