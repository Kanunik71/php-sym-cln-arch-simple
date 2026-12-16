<?php

declare(strict_types=1);

namespace App\Application\Service\Task\Lifecycle;

use App\Application\Exception\Task\TaskNotFoundException;
use App\Application\Policy\Task\TaskAccessPolicy;
use App\Application\Port\Task\TaskRepositoryInterface;

final readonly class TaskReferenceService
{
    public function __construct(
        private TaskAccessPolicy $taskAccessPolicy,
        private TaskRepositoryInterface $taskRepository,
    ) {
    }

    /**
     * Locks task rows FOR UPDATE and asserts every id exists and is accessible
     * to the user. The task row lock serializes the access check with
     * task_users writers (they hold the same task row lock), so the loaded
     * membership cannot change before commit. Missing ids are classified by
     * source: the route task is a missing resource, a payload id is a broken
     * payload. Must be called inside the write transaction.
     *
     * @param list<string> $taskIds
     */
    public function lockForUpdateAndAssertAccessible(array $taskIds, ?string $routeTaskId, string $userId): void
    {
        if ($taskIds === []) {
            return;
        }

        $uniqueTaskIds = array_values(array_unique($taskIds));

        $tasksById = $this->taskRepository->lockForUpdateByIds($uniqueTaskIds);

        $usersByTaskId = $this->taskRepository->listUsersByTaskIds($uniqueTaskIds);

        foreach ($uniqueTaskIds as $taskId) {
            if (!isset($tasksById[$taskId])) {
                throw $taskId === $routeTaskId ? TaskNotFoundException::forResource($taskId) : TaskNotFoundException::forPayload($taskId);
            }

            $this->taskAccessPolicy->assertUserCanAccess($usersByTaskId[$taskId] ?? [], $userId);
        }
    }
}
