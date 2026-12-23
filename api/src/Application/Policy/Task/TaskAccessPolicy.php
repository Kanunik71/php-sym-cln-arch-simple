<?php

declare(strict_types=1);

namespace App\Application\Policy\Task;

use App\Application\Model\Task\TaskUserModel;
use App\Application\Service\Task\Lifecycle\TaskUserListService;

final readonly class TaskAccessPolicy
{
    public function isOwner(string $ownerId, string $userId): bool
    {
        return $ownerId === $userId;
    }

    /**
     * @param list<TaskUserModel> $users
     */
    public function canAccess(array $users, string $userId): bool
    {
        return TaskUserListService::belongsTo($users, $userId);
    }

    /**
     * @param list<string>                       $taskIds
     * @param array<string, list<TaskUserModel>> $usersByTaskId
     */
    public function canAccessAll(array $taskIds, array $usersByTaskId, string $userId): bool
    {
        foreach ($taskIds as $taskId) {
            if (!$this->canAccess($usersByTaskId[$taskId] ?? [], $userId)) {
                return false;
            }
        }

        return true;
    }
}
