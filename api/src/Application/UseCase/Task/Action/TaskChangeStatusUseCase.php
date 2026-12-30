<?php

declare(strict_types=1);

namespace App\Application\UseCase\Task\Action;

use App\Application\Enum\Task\TaskStatusEnum;
use App\Application\Enum\Task\TaskUserStatusEnum;
use App\Application\Exception\Task\TaskNotFoundException;
use App\Application\Exception\Task\UnauthorizedTaskAccessException;
use App\Application\Exception\User\UserNotFoundException;
use App\Application\Exception\ValidationException;
use App\Application\Model\Task\Action\TaskChangeStatusModel;
use App\Application\Model\Task\Read\TaskViewModel;
use App\Application\Model\Task\TaskModel;
use App\Application\Policy\Task\ChangeTaskStatusPolicy;
use App\Application\Policy\Task\TaskAccessPolicy;
use App\Application\Port\Account\AccountRepositoryInterface;
use App\Application\Port\Task\TaskLockInterface;
use App\Application\Port\Task\TaskRepositoryInterface;
use App\Application\Port\Transaction\TransactionManagerInterface;
use App\Application\Port\User\UserLockInterface;
use App\Application\Service\Task\Lifecycle\TaskLifecycleService;
use App\Application\Service\Task\Lifecycle\TaskUserListService;

final readonly class TaskChangeStatusUseCase
{
    public function __construct(
        private ChangeTaskStatusPolicy $changeTaskStatusPolicy,
        private TaskAccessPolicy $taskAccessPolicy,
        private TaskRepositoryInterface $taskRepository,
        private TaskLockInterface $taskLock,
        private UserLockInterface $userLock,
        private AccountRepositoryInterface $accountRepository,
        private TaskLifecycleService $taskLifecycleService,
        private TransactionManagerInterface $transactionManager,
    ) {
    }

    public function execute(
        TaskChangeStatusModel $model,
        string $taskId,
        string $userId,
        string $accountId,
    ): TaskViewModel {
        $status = $this->changeTaskStatusPolicy->resolveTargetStatus($model);
        if ($status === null) {
            throw new ValidationException('Invalid status. Allowed values: Active, Canceled, Finished.');
        }

        $assignUserId = $status === TaskStatusEnum::Active ? $model->assignUserId : null;
        $assignUserId = $assignUserId !== null && $assignUserId !== '' ? $assignUserId : null;

        if ($assignUserId !== null
            && $this->accountRepository->findActiveMembership($assignUserId, $accountId) === null
        ) {
            throw UserNotFoundException::forPayload($assignUserId);
        }

        $savedTask = $this->transactionManager->run(
            function () use ($model, $status, $assignUserId, $taskId, $userId, $accountId): TaskModel {
                if ($assignUserId !== null) {
                    $this->userLock->lockForKeyShareByIds([$assignUserId])[$assignUserId]
                        ?? throw UserNotFoundException::forPayload($assignUserId);
                }

                $task = $this->taskLock->lockForUpdateByIds([$taskId], $accountId)[$taskId]
                    ?? throw TaskNotFoundException::forResource($taskId);

                $users = $this->taskRepository->listUsers($task->id);

                if (!$this->taskAccessPolicy->canAccess($users, $userId)) {
                    throw UnauthorizedTaskAccessException::create();
                }

                [$updatedTask, $usersToSave] = $this->applyStatusChange($task, $users, $status, $model);

                $saved = $this->taskRepository->save($updatedTask, $usersToSave);
                $this->taskLifecycleService->afterTaskPersisted(task: $saved);

                return $saved;
            },
        );

        return $this->taskRepository->findView($savedTask->id, $accountId)
            ?? throw TaskNotFoundException::afterGet($savedTask->id);
    }

    /**
     * @param list<\App\Application\Model\Task\TaskUserModel> $users
     *
     * @return array{0: TaskModel, 1: list<\App\Application\Model\Task\TaskUserModel>}
     */
    private function applyStatusChange(
        TaskModel $task,
        array $users,
        TaskStatusEnum $status,
        TaskChangeStatusModel $model,
    ): array {
        return match ($status) {
            TaskStatusEnum::Active => $this->activate($task, $users, $model),
            TaskStatusEnum::Canceled => [
                $task->canceled(cancelReason: $this->changeTaskStatusPolicy->resolveCancelReason($model)
                    ?? throw new ValidationException('Field "cancelReason" is required for Canceled status.')),
                $users,
            ],
            TaskStatusEnum::Finished => [$task->finished(), $users],
            TaskStatusEnum::Initial => throw new ValidationException('Invalid status. Allowed values: Active, Canceled, Finished.'),
        };
    }

    /**
     * @param list<\App\Application\Model\Task\TaskUserModel> $users
     *
     * @return array{0: TaskModel, 1: list<\App\Application\Model\Task\TaskUserModel>}
     */
    private function activate(
        TaskModel $task,
        array $users,
        TaskChangeStatusModel $model,
    ): array {
        $estimateTime = $this->changeTaskStatusPolicy->resolveEstimateTime($model);
        if ($estimateTime === null) {
            throw new ValidationException('Field "estimateTime" is required for Active status.');
        }

        $updated = $task->activated(estimateTime: $estimateTime);

        $assignUserId = $model->assignUserId;
        if ($assignUserId !== null && $assignUserId !== '') {
            $users = TaskUserListService::assign($users, $assignUserId, TaskUserStatusEnum::Active);
        }

        return [$updated, $users];
    }
}
