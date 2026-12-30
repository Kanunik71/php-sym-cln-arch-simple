<?php

declare(strict_types=1);

namespace App\Application\UseCase\Task\Action;

use App\Application\Exception\Task\TaskNotFoundException;
use App\Application\Model\Task\Action\TaskCreateModel;
use App\Application\Model\Task\Read\TaskViewModel;
use App\Application\Model\Task\TaskModel;
use App\Application\Port\Task\TaskLockInterface;
use App\Application\Port\Task\TaskRepositoryInterface;
use App\Application\Port\Transaction\TransactionManagerInterface;
use App\Application\Service\Task\Lifecycle\TaskLifecycleService;

final readonly class TaskCreateUseCase
{
    public function __construct(
        private TaskRepositoryInterface $taskRepository,
        private TaskLockInterface $taskLock,
        private TaskLifecycleService $taskLifecycleService,
        private TransactionManagerInterface $transactionManager,
    ) {
    }

    public function execute(TaskCreateModel $model, string $userId, string $accountId): TaskViewModel
    {
        $task = TaskModel::create(
            accountId: $accountId,
            name: $model->name,
            ownerId: $userId,
            estimateTime: $model->estimateTime,
            parentId: $model->parentId,
        );

        $savedTask = $this->transactionManager->run(
            function () use ($task, $model, $accountId): TaskModel {
                if ($model->parentId !== null) {
                    $this->taskLock->lockForKeyShareByIds([$model->parentId], $accountId)[$model->parentId]
                        ?? throw TaskNotFoundException::forPayload($model->parentId);
                }

                $saved = $this->taskRepository->save($task, users: []);
                $this->taskLifecycleService->afterTaskPersisted(
                    task: $saved,
                    created: true,
                );

                return $saved;
            },
        );

        return $this->taskRepository->findView($savedTask->id, $accountId)
            ?? throw TaskNotFoundException::afterGet($savedTask->id);
    }
}
