<?php

declare(strict_types=1);

namespace App\Application\Service\Task\Action;

use App\Application\Exception\Task\TaskNotFoundException;
use App\Application\Model\Task\Action\TaskCreateModel;
use App\Application\Model\Task\Read\TaskViewModel;
use App\Application\Model\Task\TaskModel;
use App\Application\Port\Task\TaskRepositoryInterface;
use App\Application\Port\TransactionManagerInterface;
use App\Application\Service\Task\Lifecycle\TaskLifecycleService;
use LogicException;

final readonly class TaskCreateService
{
    public function __construct(
        private TaskRepositoryInterface $taskRepository,
        private TaskLifecycleService $taskLifecycleService,
        private TransactionManagerInterface $transactionManager,
    ) {
    }

    public function execute(TaskCreateModel $model, string $userId): TaskViewModel
    {
        if ($model->parentId !== null) {
            $this->taskRepository->findById($model->parentId)
                ?? throw TaskNotFoundException::forPayload($model->parentId);
        }

        $task = TaskModel::create(
            name: $model->name,
            ownerId: $userId,
            estimateTime: $model->estimateTime,
            parentId: $model->parentId,
        );

        $savedTask = $this->transactionManager->run(
            fn (): TaskModel => $this->taskRepository->save($task, users: []),
        );

        $this->taskLifecycleService->afterTaskPersisted(
            task: $savedTask,
            created: true,
        );

        return $this->taskRepository->findView($savedTask->id)
            ?? throw new LogicException(sprintf('Task "%s" not found after save.', $savedTask->id));
    }
}
