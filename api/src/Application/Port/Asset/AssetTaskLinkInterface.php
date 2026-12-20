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

    /** True when the asset is linked to any task other than the excluded one. */
    public function hasOtherTaskLink(string $assetId, string $excludedTaskId): bool;

    public function belongsToTask(string $assetId, string $taskId): bool;
}
