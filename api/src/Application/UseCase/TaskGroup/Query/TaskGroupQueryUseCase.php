<?php

declare(strict_types=1);

namespace App\Application\UseCase\TaskGroup\Query;

use App\Application\Exception\Task\TaskNotFoundException;
use App\Application\Exception\Task\UnauthorizedTaskAccessException;
use App\Application\Exception\TaskGroup\TaskGroupNotFoundException;
use App\Application\Mapper\TaskGroup\TaskGroupViewModelMapper;
use App\Application\Model\TaskGroup\Read\TaskGroupViewModel;
use App\Application\Policy\Task\TaskAccessPolicy;
use App\Application\Port\Task\TaskRepositoryInterface;
use App\Application\Port\TaskGroup\TaskGroupRepositoryInterface;
use App\Application\Port\TaskGroup\TaskGroupTaskLinkInterface;

final readonly class TaskGroupQueryUseCase
{
    public function __construct(
        private TaskAccessPolicy $taskAccessPolicy,
        private TaskRepositoryInterface $taskRepository,
        private TaskGroupRepositoryInterface $taskGroupRepository,
        private TaskGroupTaskLinkInterface $taskGroupTaskLink,
    ) {
    }

    public function execute(
        string $userId,
        string $taskId,
        string $taskGroupId,
        string $accountId,
    ): TaskGroupViewModel {
        $task = $this->taskRepository->findById($taskId, $accountId) ?? throw TaskNotFoundException::forResource($taskId);

        if (!$this->taskAccessPolicy->canAccess($this->taskRepository->listUsers($task->id), $userId)) {
            throw UnauthorizedTaskAccessException::create();
        }

        $taskGroup = $this->taskGroupRepository->findById($taskGroupId, $accountId)
            ?? throw TaskGroupNotFoundException::forResource($taskGroupId);

        if (!$this->taskGroupTaskLink->contains($taskGroupId, $taskId)) {
            throw TaskGroupNotFoundException::forResource($taskGroupId);
        }

        return TaskGroupViewModelMapper::fromModel($taskGroup);
    }
}
