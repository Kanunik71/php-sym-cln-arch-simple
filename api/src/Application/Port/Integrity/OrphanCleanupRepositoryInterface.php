<?php

declare(strict_types=1);

namespace App\Application\Port\Integrity;

/**
 * Read-only lookup of user ids referenced by owned rows but absent from the
 * users table. Repairs are delegated to the owning entity use cases.
 */
interface OrphanCleanupRepositoryInterface
{
    /**
     * Keyset batch of distinct owner/user ids referenced by aggregates and
     * absent from the users table.
     *
     * @return list<string>
     */
    public function listMissingOwnerIdsBatch(string $cursor, int $limit): array;
}
