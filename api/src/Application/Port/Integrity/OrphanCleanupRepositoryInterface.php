<?php

declare(strict_types=1);

namespace App\Application\Port\Integrity;

/**
 * Read-only lookup of parent ids referenced by rows but absent from their
 * parent tables. Repairs are delegated to the owning repositories/use cases.
 */
interface OrphanCleanupRepositoryInterface
{
    /**
     * Keyset batch of distinct user ids referenced by technical rows
     * (task_users, file_uploads, user_notification_preferences, account_users)
     * and absent from the users table.
     *
     * @return list<string>
     */
    public function listMissingUserIdsBatch(string $cursor, int $limit): array;

    /**
     * Keyset batch of distinct account ids referenced by technical rows
     * (file_uploads, user_notification_preferences, account_users)
     * and absent from the accounts table.
     *
     * @return list<string>
     */
    public function listMissingAccountIdsBatch(string $cursor, int $limit): array;
}
