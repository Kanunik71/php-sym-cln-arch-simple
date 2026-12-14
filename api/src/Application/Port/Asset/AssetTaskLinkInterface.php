<?php

declare(strict_types=1);

namespace App\Application\Port\Asset;

/**
 * Association between the Asset and Task aggregates (asset_task link table).
 *
 * It is not part of either aggregate's own persistence: replace() sets the full
 * set of links, attach()/detach() mutate a single link idempotently.
 */
interface AssetTaskLinkInterface
{
    /** @param list<string> $taskIds */
    public function replace(string $assetId, array $taskIds): void;

    public function attach(string $assetId, string $taskId): void;

    public function detach(string $assetId, string $taskId): void;

    /** @return list<string> */
    public function listTaskIds(string $assetId): array;

    /** @return list<string> */
    public function listAssetIdsByTaskId(string $taskId): array;

    public function belongsToTask(string $assetId, string $taskId): bool;
}
