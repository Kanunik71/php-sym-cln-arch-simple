<?php

declare(strict_types=1);

namespace App\Application\Port\Task;

use App\Application\Enum\Task\TaskStatusEnum;
use App\Application\Model\Common\PaginationModel;
use App\Application\Model\Task\Read\TaskPageModel;
use App\Application\Model\Task\Read\TaskViewModel;
use App\Application\Model\Task\TaskModel;
use App\Application\Model\Task\TaskUserModel;

interface TaskRepositoryInterface
{
    /**
     * @param list<TaskUserModel>|null $users null = leave existing task_users unchanged
     */
    public function save(TaskModel $task, ?array $users = null): TaskModel;

    public function findById(string $id, string $accountId): ?TaskModel;

    public function findView(string $id, string $accountId): ?TaskViewModel;

    /**
     * @param list<string> $ids
     *
     * @return list<TaskModel>
     */
    public function listByIds(array $ids, string $accountId): array;

    public function listViewPageByUserId(string $accountId, string $userId, PaginationModel $pagination): TaskPageModel;

    /** @return list<TaskUserModel> */
    public function listUsers(string $taskId): array;

    /**
     * @param list<string> $taskIds
     *
     * @return array<string, list<TaskUserModel>>
     */
    public function listUsersByTaskIds(array $taskIds): array;

    /**
     * @param list<string> $ids
     *
     * @return array<string, TaskStatusEnum>
     */
    public function listStatusesByIds(array $ids): array;

    public function delete(TaskModel $task): void;

    public function deleteUsersByTaskId(string $taskId): void;

    public function clearChildrenParentId(string $taskId): void;

    public function deleteUsersByUserId(string $userId): void;

    public function deleteUsersByUserIdAndAccountId(string $userId, string $accountId): void;

    /**
     * Deletes one batch of task_users rows whose task row is missing.
     */
    public function deleteOrphanedTaskUsersBatch(int $limit): int;

    /**
     * Clears parent_id of one batch of tasks whose parent task row is missing.
     */
    public function clearOrphanedTaskParentsBatch(int $limit): int;
}
