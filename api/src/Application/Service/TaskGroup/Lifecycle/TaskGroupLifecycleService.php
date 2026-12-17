<?php

declare(strict_types=1);

namespace App\Application\Service\TaskGroup\Lifecycle;

use App\Application\Model\TaskGroup\TaskGroupModel;
use App\Application\Port\TaskGroup\TaskGroupRepositoryInterface;

final readonly class TaskGroupLifecycleService
{
    public function __construct(
        private TaskGroupRepositoryInterface $taskGroupRepository,
    ) {
    }

    public function delete(TaskGroupModel $taskGroup): void
    {
        $this->taskGroupRepository->delete($taskGroup);
    }
}
