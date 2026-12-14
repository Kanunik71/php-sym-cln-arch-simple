<?php

declare(strict_types=1);

namespace App\Application\Policy\TaskGroup;

use App\Application\Exception\TaskGroup\TaskGroupNotFoundException;
use App\Application\Exception\TaskGroup\UnauthorizedTaskGroupAccessException;
use App\Application\Port\TaskGroup\TaskGroupTaskLinkInterface;

final readonly class TaskGroupAccessPolicy
{
    public function __construct(
        private TaskGroupTaskLinkInterface $taskGroupTaskLink,
    ) {
    }

    public function assertOwner(string $ownerId, string $userId): void
    {
        if ($ownerId !== $userId) {
            throw UnauthorizedTaskGroupAccessException::create();
        }
    }

    public function assertContainsTaskIo(string $taskGroupId, string $taskId): void
    {
        if (!$this->taskGroupTaskLink->contains($taskGroupId, $taskId)) {
            throw TaskGroupNotFoundException::forResource($taskGroupId);
        }
    }
}
