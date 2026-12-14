<?php

declare(strict_types=1);

namespace App\Application\Policy\TaskGroup;

use App\Application\Exception\TaskGroup\TaskGroupNotFoundException;
use App\Application\Exception\TaskGroup\UnauthorizedTaskGroupAccessException;

final readonly class TaskGroupAccessPolicy
{
    public function assertOwner(string $ownerId, string $userId): void
    {
        if ($ownerId !== $userId) {
            throw UnauthorizedTaskGroupAccessException::create();
        }
    }

    public function assertContainsTask(string $taskGroupId, bool $contains): void
    {
        if (!$contains) {
            throw TaskGroupNotFoundException::forResource($taskGroupId);
        }
    }
}
