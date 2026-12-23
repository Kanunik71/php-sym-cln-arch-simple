<?php

declare(strict_types=1);

namespace App\Application\Policy\User;

final readonly class UserAccessPolicy
{
    public function isSelf(string $userId, string $currentUserId): bool
    {
        return $userId === $currentUserId;
    }
}
