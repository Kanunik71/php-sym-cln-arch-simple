<?php

declare(strict_types=1);

namespace App\Application\Policy\User;

final readonly class UpdateUserPolicy
{
    public function __construct(
        private UserAccessPolicy $userAccessPolicy,
    ) {
    }

    public function assertCanUpdate(string $userId, string $currentUserId): void
    {
        $this->userAccessPolicy->assertSelfAccess($userId, $currentUserId);
    }
}
