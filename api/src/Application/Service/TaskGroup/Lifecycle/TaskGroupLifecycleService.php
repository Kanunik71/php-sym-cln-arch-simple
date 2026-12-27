<?php

declare(strict_types=1);

namespace App\Application\Service\TaskGroup\Lifecycle;

use App\Application\Model\TaskGroup\TaskGroupModel;
use App\Application\Port\TaskGroup\TaskGroupRepositoryInterface;
use App\Application\Port\TaskGroup\TaskGroupTaskLinkInterface;

final readonly class TaskGroupLifecycleService
{
    public function __construct(
        private TaskGroupRepositoryInterface $taskGroupRepository,
        private TaskGroupTaskLinkInterface $taskGroupTaskLink,
    ) {
    }

    public function delete(TaskGroupModel $taskGroup): void
    {
        $this->taskGroupTaskLink->detachByGroupId($taskGroup->id);
        $this->taskGroupRepository->delete($taskGroup);
    }
}
