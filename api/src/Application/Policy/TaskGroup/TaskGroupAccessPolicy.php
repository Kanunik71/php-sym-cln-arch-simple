<?php

declare(strict_types=1);

namespace App\Application\Policy\TaskGroup;

final readonly class TaskGroupAccessPolicy
{
    public function isOwner(string $ownerId, string $userId): bool
    {
        return $ownerId === $userId;
    }
}
