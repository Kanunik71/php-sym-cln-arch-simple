<?php

declare(strict_types=1);

namespace App\Application\Port\Asset;

use App\Application\Model\Asset\AssetModel;

/**
 * Pessimistic row locks on the assets table inside the current transaction.
 *
 * Only UseCase may depend on this port: Services receive already locked models.
 */
interface AssetLockInterface
{
    /**
     * Pessimistic row lock FOR UPDATE inside the current transaction: the
     * asset is about to be modified/deleted. Conflicting writers wait until
     * commit/rollback. Missing ids are absent from the result map.
     *
     * @param list<string> $ids
     *
     * @return array<string, AssetModel> map keyed by asset id
     */
    public function lockForUpdateByIds(array $ids): array;

    /**
     * Pessimistic key-share row lock FOR KEY SHARE inside the current
     * transaction: the asset is only referenced; ordinary updates are not
     * blocked, but delete/PK update waits. Missing ids are absent from the
     * result map.
     *
     * @param list<string> $ids
     *
     * @return array<string, AssetModel> map keyed by asset id
     */
    public function lockForKeyShareByIds(array $ids): array;
}
