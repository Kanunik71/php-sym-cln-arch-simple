<?php

declare(strict_types=1);

namespace App\Application\Port\TaskGroup;

/**
 * Association between the TaskGroup and Task aggregates (task_group_task link table).
 *
 * It is not part of either aggregate's own persistence: replace() sets the full
 * set of links, attach()/detach() mutate a single link idempotently.
 */
interface TaskGroupTaskLinkInterface
{
    /** @param list<string> $taskIds */
    public function replace(string $taskGroupId, array $taskIds): void;

    public function attach(string $taskGroupId, string $taskId): void;

    public function detach(string $taskGroupId, string $taskId): void;

    /** Detaches every link of the task group in one statement (group delete). */
    public function detachByGroupId(string $taskGroupId): void;

    /**
     * Deletes one batch of links whose group or task row is missing.
     * Returns task_group_id per deleted link row with duplicates preserved.
     *
     * @return list<string>
     */
    public function deleteOrphanedBatch(int $limit): array;

    public function contains(string $taskGroupId, string $taskId): bool;
}
