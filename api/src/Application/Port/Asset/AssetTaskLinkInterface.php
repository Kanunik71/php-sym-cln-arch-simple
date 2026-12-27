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

    /** Detaches every link of the task in one statement (task delete). */
    public function detachByTaskId(string $taskId): void;

    /**
     * Detaches every link of the assets in one statement (asset delete).
     *
     * @param list<string> $assetIds
     */
    public function detachByAssetIds(array $assetIds): void;

    /**
     * Deletes one batch of links whose asset or task row is missing.
     */
    public function deleteOrphanedBatch(int $limit): int;
}
