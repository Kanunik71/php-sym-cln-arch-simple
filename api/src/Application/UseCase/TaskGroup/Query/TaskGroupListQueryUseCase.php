<?php

declare(strict_types=1);

namespace App\Application\UseCase\TaskGroup\Query;

use App\Application\Exception\Task\TaskNotFoundException;
use App\Application\Exception\Task\UnauthorizedTaskAccessException;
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
    public function execute(string $userId, string $taskId, string $accountId): array
    {
        $task = $this->taskRepository->findById($taskId, $accountId) ?? throw TaskNotFoundException::forResource($taskId);

        if (!$this->taskAccessPolicy->canAccess($this->taskRepository->listUsers($task->id), $userId)) {
            throw UnauthorizedTaskAccessException::create();
        }

        $taskGroups = $this->taskGroupRepository->listByTaskId($taskId, $accountId);

        return TaskGroupViewModelMapper::fromModelList($taskGroups);
    }
}
