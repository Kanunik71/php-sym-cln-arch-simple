<?php

declare(strict_types=1);

namespace App\Application\Policy\Task;

use App\Application\Exception\Task\UnauthorizedTaskAccessException;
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
}
