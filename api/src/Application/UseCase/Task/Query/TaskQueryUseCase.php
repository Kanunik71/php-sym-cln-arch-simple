<?php

declare(strict_types=1);

namespace App\Application\UseCase\Task\Query;

use App\Application\Exception\Task\TaskNotFoundException;
use App\Application\Exception\Task\UnauthorizedTaskAccessException;
use App\Application\Model\Task\Read\TaskViewModel;
use App\Application\Policy\Task\TaskAccessPolicy;
use App\Application\Port\Task\TaskRepositoryInterface;

final readonly class TaskQueryUseCase
{
    public function __construct(
        private TaskAccessPolicy $taskAccessPolicy,
        private TaskRepositoryInterface $taskRepository,
    ) {
    }

    public function execute(string $taskId, string $userId, string $accountId): TaskViewModel
    {
        $task = $this->taskRepository->findById($taskId, $accountId)
            ?? throw TaskNotFoundException::forResource($taskId);

        if (!$this->taskAccessPolicy->canAccess($this->taskRepository->listUsers($task->id), $userId)) {
            throw UnauthorizedTaskAccessException::create();
        }

        return $this->taskRepository->findView($taskId, $accountId)
            ?? throw TaskNotFoundException::forResource($taskId);
    }
}
