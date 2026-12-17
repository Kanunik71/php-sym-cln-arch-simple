<?php

declare(strict_types=1);

namespace App\Application\Model\User\Read;

final readonly class UserDeletionCleanupResultModel
{
    public function __construct(
        public int $purgedUsers,
    ) {
    }
}
