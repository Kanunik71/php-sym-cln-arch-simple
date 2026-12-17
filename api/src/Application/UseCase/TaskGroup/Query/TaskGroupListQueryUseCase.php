<?php

declare(strict_types=1);

namespace App\Application\UseCase\TaskGroup\Query;

use App\Application\Exception\Task\TaskNotFoundException;
use App\Application\Mapper\TaskGroup\TaskGroupViewModelMapper;
use App\Application\Model\TaskGroup\Read\TaskGroupViewModel;
use App\Application\Policy\Task\TaskAccessPolicy;
use App\Application\Port\Task\TaskRepositoryInterface;
use App\Application\Port\TaskGroup\TaskGroupRepositoryInterface;

final readonly class TaskGroupListQueryUseCase
{
    public function __construct(
        private TaskAccessPolicy $taskAccessPolicy,
        private TaskRepositoryInterface $taskRepository,
        private TaskGroupRepositoryInterface $taskGroupRepository,
    ) {
    }

    /** @return list<TaskGroupViewModel> */
    public function execute(string $userId, string $taskId): array
    {
        $task = $this->taskRepository->findById($taskId) ?? throw TaskNotFoundException::forResource($taskId);

        $this->taskAccessPolicy->assertUserCanAccess($this->taskRepository->listUsers($task->id), $userId);

        $taskGroups = $this->taskGroupRepository->listByTaskId($taskId);

        return TaskGroupViewModelMapper::fromModelList($taskGroups);
    }
}
