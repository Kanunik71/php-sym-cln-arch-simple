<?php

declare(strict_types=1);

namespace App\Tests\Support\Trait\TestBed;

use App\Application\Enum\Account\AccountRoleEnum;
use App\Application\Enum\Task\TaskStatusEnum;
use App\Application\Enum\Task\TaskUserStatusEnum;
use App\Application\Model\Account\AccountMemberModel;
use App\Application\Model\Account\AccountModel;
use App\Application\Model\Task\TaskModel;
use App\Application\Model\Task\TaskUserModel;
use App\Application\Port\Task\TaskRepositoryInterface;
use App\Shared\Utils\UidUtils;
use DateTimeImmutable;

trait TaskTestBedTrait
{
    public function taskRepository(): TaskRepositoryInterface
    {
        return $this->tasks;
    }

    public function createAccountFor(string $ownerId, string $name = 'Account'): string
    {
        $account = $this->run(
            fn (): AccountModel => $this->accounts->save(AccountModel::create($name, $ownerId)),
        );
        $this->addAccountMember($account->id, $ownerId, AccountRoleEnum::Owner);

        return $account->id;
    }

    public function addAccountMember(
        string $accountId,
        string $userId,
        AccountRoleEnum $role = AccountRoleEnum::Member,
    ): void {
        $this->run(
            fn (): AccountMemberModel => $this->accounts->addMember(
                AccountMemberModel::create($accountId, $userId, $role),
            ),
        );
    }

    /**
     * @param list<TaskUserModel> $users
     */
    public function createTask(
        string $accountId,
        string $ownerId,
        string $name = 'Task',
        TaskStatusEnum $status = TaskStatusEnum::Initial,
        ?string $parentId = null,
        ?int $estimateTime = null,
        ?string $cancelReason = null,
        ?DateTimeImmutable $finishedDate = null,
        ?DateTimeImmutable $cancellationDate = null,
        array $users = [],
        ?string $id = null,
        ?DateTimeImmutable $createdAt = null,
    ): TaskModel {
        $now = $createdAt ?? new DateTimeImmutable();

        return $this->run(fn (): TaskModel => $this->tasks->save(
            new TaskModel(
                id: $id ?? UidUtils::generateString(),
                accountId: $accountId,
                ownerId: $ownerId,
                name: $name,
                parentId: $parentId,
                estimateTime: $estimateTime,
                status: $status,
                createdAt: $now,
                updatedAt: $now,
                cancelReason: $cancelReason,
                finishedDate: $finishedDate,
                cancellationDate: $cancellationDate,
            ),
            users: $users,
        ));
    }

    public function createActiveTask(
        string $accountId,
        string $userId,
        string $name = 'Task',
        int $estimateTime = 60,
        ?string $parentId = null,
        ?string $ownerId = null,
    ): TaskModel {
        return $this->createTask(
            accountId: $accountId,
            ownerId: $ownerId ?? $userId,
            name: $name,
            status: TaskStatusEnum::Active,
            parentId: $parentId,
            estimateTime: $estimateTime,
            users: [TaskUserModel::create($userId, TaskUserStatusEnum::Active)],
        );
    }

    public function createFinishedTask(
        string $accountId,
        string $userId,
        string $name = 'Task',
        int $estimateTime = 60,
        ?string $parentId = null,
        ?string $id = null,
        ?string $ownerId = null,
    ): TaskModel {
        return $this->createTask(
            accountId: $accountId,
            ownerId: $ownerId ?? $userId,
            name: $name,
            status: TaskStatusEnum::Finished,
            parentId: $parentId,
            estimateTime: $estimateTime,
            finishedDate: new DateTimeImmutable(),
            users: [TaskUserModel::create($userId, TaskUserStatusEnum::Finished)],
            id: $id,
        );
    }

    public function createCanceledTask(
        string $accountId,
        string $userId,
        string $cancelReason,
        string $name = 'Task',
        int $estimateTime = 60,
        ?string $parentId = null,
        ?string $ownerId = null,
    ): TaskModel {
        return $this->createTask(
            accountId: $accountId,
            ownerId: $ownerId ?? $userId,
            name: $name,
            status: TaskStatusEnum::Canceled,
            parentId: $parentId,
            estimateTime: $estimateTime,
            cancelReason: $cancelReason,
            cancellationDate: new DateTimeImmutable(),
            users: [TaskUserModel::create($userId, TaskUserStatusEnum::Active)],
        );
    }

    public function findTaskById(string $id, string $accountId): ?TaskModel
    {
        return $this->tasks->findById($id, $accountId);
    }
}
