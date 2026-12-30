<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Query\Task;

use App\Application\Enum\Task\TaskUserStatusEnum;

/**
 * Read projection of a task_users row (user id + status) for Relations.
 */
final readonly class TaskUserRow
{
    public function __construct(
        public string $userId,
        public TaskUserStatusEnum $status,
    ) {
    }
}
