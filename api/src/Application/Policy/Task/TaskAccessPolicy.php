<?php

declare(strict_types=1);

namespace App\Application\Policy\Task;

use App\Application\Exception\Task\TaskNotFoundException;
use App\Application\Exception\Task\UnauthorizedTaskAccessException;
use App\Application\Model\Task\TaskModel;
use App\Application\Model\Task\TaskUserModel;
use App\Application\Service\Task\Lifecycle\TaskUserListService;

final readonly class TaskAccessPolicy
{
    public function assertOwner(string $ownerId, string $userId): void
    {
        if ($ownerId !== $userId) {
            throw UnauthorizedTaskAccessException::create();
        }
    }

    /**
     * @param list<TaskUserModel> $users
     */
    public function assertUserCanAccess(array $users, string $userId): void
    {
        if (!TaskUserListService::belongsTo($users, $userId)) {
            throw UnauthorizedTaskAccessException::create();
        }
    }

    /**
     * Facts are locked task rows and their task_users membership.
     *
     * Missing ids are classified by source: the route task is a missing
     * resource, a payload id is a broken payload.
     *
     * @param list<string>                       $taskIds
     * @param array<string, TaskModel>           $tasksById
     * @param array<string, list<TaskUserModel>> $usersByTaskId
     */
    public function assertTasksAccessible(
        array $taskIds,
        array $tasksById,
        array $usersByTaskId,
        ?string $routeTaskId,
        string $userId,
    ): void {
        foreach ($taskIds as $taskId) {
            if (!isset($tasksById[$taskId])) {
                throw $taskId === $routeTaskId ? TaskNotFoundException::forResource($taskId) : TaskNotFoundException::forPayload($taskId);
            }

            $this->assertUserCanAccess($usersByTaskId[$taskId] ?? [], $userId);
        }
    }
}
