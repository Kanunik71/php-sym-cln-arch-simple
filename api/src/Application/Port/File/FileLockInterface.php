<?php

declare(strict_types=1);

namespace App\Application\Port\File;

use App\Application\Model\File\FileModel;

/**
 * Pessimistic row locks on the files table inside the current transaction.
 *
 * Only UseCase may depend on this port: Services receive already locked models.
 */
interface FileLockInterface
{
    /**
     * Pessimistic row lock FOR UPDATE inside the current transaction: the file
     * is about to be modified/deleted. Conflicting writers wait until
     * commit/rollback. Ids are deduplicated and locked in id order to prevent
     * deadlocks. Missing ids are absent from the result map.
     *
     * @param list<string> $ids
     *
     * @return array<string, FileModel> map keyed by file id
     */
    public function lockForUpdateByIds(array $ids): array;

    /**
     * Pessimistic key-share row lock FOR KEY SHARE inside the current
     * transaction: the file is only referenced; ordinary updates are not
     * blocked, but delete/PK update waits. Missing ids are absent from the
     * result map.
     *
     * @param list<string> $ids
     *
     * @return array<string, FileModel> map keyed by file id
     */
    public function lockForKeyShareByIds(array $ids): array;
}
