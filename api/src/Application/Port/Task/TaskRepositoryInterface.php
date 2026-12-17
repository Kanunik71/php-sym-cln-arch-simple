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

    public function findById(string $id): ?TaskModel;

    public function findView(string $id): ?TaskViewModel;

    /**
     * @param list<string> $ids
     *
     * @return list<TaskModel>
     */
    public function listByIds(array $ids): array;

    public function listViewPageByUserId(string $userId, PaginationModel $pagination): TaskPageModel;

    /** @return list<TaskModel> */
    public function listByUserId(string $userId): array;

    /** @return list<TaskModel> */
    public function listByOwnerId(string $ownerId): array;

    /**
     * Keyset batch of ids of tasks owned by the user, ordered by id ascending.
     *
     * @return list<string>
     */
    public function listOwnedTaskIdsBatch(string $ownerId, string $cursor, int $limit): array;

    /**
     * Keyset batch of ids of tasks where the user is a participant, ordered by id ascending.
     *
     * @return list<string>
     */
    public function listParticipantTaskIdsBatch(string $userId, string $cursor, int $limit): array;

    /** @return list<TaskUserModel> */
    public function listUsers(string $taskId): array;

    /**
     * @param list<string> $taskIds
     *
     * @return array<string, list<TaskUserModel>> map keyed by task id; an open task maps to an empty list
     */
    public function listUsersByTaskIds(array $taskIds): array;

    /**
     * Locks existing task_users rows of the given tasks FOR KEY SHARE (blocks
     * their deletion until commit) and returns the membership snapshot.
     *
     * @param list<string> $taskIds
     *
     * @return array<string, list<TaskUserModel>> map keyed by task id; an open task maps to an empty list
     */
    public function lockUsersForKeyShareByTaskIds(array $taskIds): array;

    /**
     * @param list<string> $ids
     *
     * @return array<string, TaskStatusEnum>
     */
    public function listStatusesByIds(array $ids): array;

    /**
     * Pessimistic row lock FOR UPDATE inside the current transaction: the task
     * is about to be modified/deleted or its membership is checked/changed.
     * Conflicting writers wait until commit/rollback. Missing ids are absent
     * from the result map.
     *
     * @param list<string> $ids
     *
     * @return array<string, TaskModel> map keyed by task id
     */
    public function lockForUpdateByIds(array $ids): array;

    /**
     * Pessimistic key-share row lock FOR KEY SHARE inside the current
     * transaction: the task is only referenced; ordinary updates are not
     * blocked, but delete/PK update waits. Missing ids are absent from the
     * result map.
     *
     * @param list<string> $ids
     *
     * @return array<string, TaskModel> map keyed by task id
     */
    public function lockForKeyShareByIds(array $ids): array;

    public function delete(TaskModel $task): void;
}
