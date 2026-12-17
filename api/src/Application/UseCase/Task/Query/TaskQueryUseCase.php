<?php

declare(strict_types=1);

namespace App\Application\UseCase\Task\Query;

use App\Application\Exception\Task\TaskNotFoundException;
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

    public function execute(string $taskId, string $userId): TaskViewModel
    {
        $task = $this->taskRepository->findById($taskId) ?? throw TaskNotFoundException::forResource($taskId);

        $this->taskAccessPolicy->assertUserCanAccess($this->taskRepository->listUsers($task->id), $userId);

        return $this->taskRepository->findView($taskId) ?? throw TaskNotFoundException::forResource($taskId);
    }
}
