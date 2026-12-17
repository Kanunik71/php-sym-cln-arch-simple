<?php

declare(strict_types=1);

namespace App\Tests\Application\Service\User\Action;

use App\Application\Enum\Notification\NotificationTypeEnum;
use App\Application\Enum\Task\TaskUserStatusEnum;
use App\Application\Model\File\FileModel;
use App\Application\Model\Task\TaskUserModel;
use App\Application\Port\Auth\RefreshTokenRepositoryInterface;
use App\Application\Port\File\FileStorageInterface;
use App\Application\Port\TransactionManagerInterface;
use App\Application\Service\Asset\Action\AssetDeleteOwnedByUserService;
use App\Application\Service\File\Action\FileDeleteOwnedByUserService;
use App\Application\Service\Notification\Action\NotificationPreferenceDeleteOwnedByUserService;
use App\Application\Service\Task\Action\TaskDeleteOwnedByUserService;
use App\Application\Service\Task\Action\TaskUnassignUserService;
use App\Application\Service\Task\Lifecycle\TaskLifecycleService;
use App\Application\Service\Task\Lifecycle\TaskUserListService;
use App\Application\Service\TaskGroup\Action\TaskGroupDeleteOwnedByUserService;
use App\Application\Service\User\Action\UserDeleteService;
use App\Application\Service\User\Action\UserDeletionCleanupService;
use App\Application\Utils\Collection\BatchUtils;
use App\Tests\DatabaseTestCase;

final class UserDeletionCleanupServiceTest extends DatabaseTestCase
{
    public function testPurgesSoftDeletedUserAndKeepsForeignData(): void
    {
        $user = $this->bed->createUser(email: 'john@example.com');
        $other = $this->bed->createUser(email: 'other@example.com');
        $userId = $user->getId();

        $sharedTask = $this->bed->createTask(
            ownerId: $other->getId(),
            name: 'Shared task',
            users: [
                TaskUserModel::create($userId, TaskUserStatusEnum::Initial),
                TaskUserModel::create($other->getId(), TaskUserStatusEnum::Initial),
            ],
        );
        $ownedTask = $this->bed->createTask(ownerId: $userId, name: 'Own task');
        $asset = $this->bed->createAssetForTask($sharedTask->getId(), $userId, 'Laptop', 999.99);
        $file = $this->bed->uploadTmpImage($userId);
        $ownGroup = $this->bed->createTaskGroupForTask($sharedTask->getId(), $userId, 'Own');
        $foreignGroup = $this->bed->createTaskGroupForTask($sharedTask->getId(), $other->getId(), 'Foreign');

        $this->bed->get(UserDeleteService::class)->execute(
            userId: $userId,
            currentUserId: $userId,
        );

        $result = $this->bed->get(UserDeletionCleanupService::class)->execute();
        self::assertSame(1, $result->purgedUsers);

        $this->bed->clear();

        self::assertSame([], $this->bed->userRepository()->listDeletedIdsBatch(BatchUtils::FIRST_CURSOR, 10));
        self::assertNull($this->bed->findUserById($userId));
        self::assertNull($this->bed->findAssetById($asset->id));
        self::assertNull($this->bed->findTaskById($ownedTask->getId()));
        self::assertNull($this->bed->findFileById($file->id));
        self::assertNull($this->bed->findTaskGroupById($ownGroup->id));
        self::assertNull($this->bed->findNotificationPreference($userId, NotificationTypeEnum::UserUpdated));

        $remainingTask = $this->bed->findTaskById($sharedTask->getId());
        self::assertNotNull($remainingTask);
        $users = $this->bed->taskRepository()->listUsers($remainingTask->id);
        self::assertFalse(TaskUserListService::has($users, $userId));
        self::assertTrue(TaskUserListService::has($users, $other->getId()));
        self::assertNotNull($this->bed->findTaskGroupById($foreignGroup->id));

        $storage = $this->bed->get(FileStorageInterface::class);
        self::assertTrue($storage->exists(FileModel::storageKey($file->id)));
        $this->bed->relayOutbox();
        self::assertFalse($storage->exists(FileModel::storageKey($file->id)));
    }

    public function testProcessesOwnedTasksInConfiguredBatches(): void
    {
        $user = $this->bed->createUser(email: 'john@example.com');
        $userId = $user->getId();
        $tasks = [
            $this->bed->createTask(ownerId: $userId, name: 'First'),
            $this->bed->createTask(ownerId: $userId, name: 'Second'),
            $this->bed->createTask(ownerId: $userId, name: 'Third'),
        ];

        $this->bed->get(UserDeleteService::class)->execute(
            userId: $userId,
            currentUserId: $userId,
        );

        $cleanup = new UserDeletionCleanupService(
            userRepository: $this->bed->userRepository(),
            refreshTokenRepository: $this->bed->get(RefreshTokenRepositoryInterface::class),
            taskDeleteOwnedByUserService: new TaskDeleteOwnedByUserService(
                taskRepository: $this->bed->taskRepository(),
                taskLifecycleService: $this->bed->get(TaskLifecycleService::class),
                transactionManager: $this->bed->get(TransactionManagerInterface::class),
                batchSize: 1,
                batchJitterMs: 0,
            ),
            taskUnassignUserService: $this->bed->get(TaskUnassignUserService::class),
            assetDeleteOwnedByUserService: $this->bed->get(AssetDeleteOwnedByUserService::class),
            fileDeleteOwnedByUserService: $this->bed->get(FileDeleteOwnedByUserService::class),
            taskGroupDeleteOwnedByUserService: $this->bed->get(TaskGroupDeleteOwnedByUserService::class),
            preferenceDeleteOwnedByUserService: $this->bed->get(NotificationPreferenceDeleteOwnedByUserService::class),
            transactionManager: $this->bed->get(TransactionManagerInterface::class),
            batchSize: 1,
            batchJitterMs: 0,
        );

        self::assertSame(1, $cleanup->execute()->purgedUsers);

        $this->bed->clear();
        foreach ($tasks as $task) {
            self::assertNull($this->bed->findTaskById($task->getId()));
        }
        self::assertNull($this->bed->findUserById($userId));
    }
}
