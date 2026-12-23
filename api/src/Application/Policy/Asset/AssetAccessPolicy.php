<?php

declare(strict_types=1);

namespace App\Application\Policy\Asset;

final readonly class AssetAccessPolicy
{
    public function canAccess(string $ownerId, string $userId): bool
    {
        return $ownerId === $userId;
    }
}
