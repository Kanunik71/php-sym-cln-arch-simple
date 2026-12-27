<?php

declare(strict_types=1);

namespace App\Tests\Application\UseCase\User\Action;

use App\Application\Enum\Task\TaskUserStatusEnum;
use App\Application\Model\File\Action\FileUploadInitModel;
use App\Application\Model\File\FileModel;
use App\Application\Model\Task\TaskUserModel;
use App\Application\Port\Auth\RefreshTokenRepositoryInterface;
use App\Application\Port\File\FileStorageInterface;
use App\Application\Port\File\FileUploadRepositoryInterface;
use App\Application\Port\Task\TaskLockInterface;
use App\Application\Port\TransactionManagerInterface;
use App\Application\Service\Task\Lifecycle\TaskLifecycleService;
use App\Application\Service\Task\Lifecycle\TaskUserListService;
use App\Application\UseCase\Asset\Action\AssetDeleteOwnedByUserUseCase;
use App\Application\UseCase\File\Action\FileDeleteOwnedByUserUseCase;
use App\Application\UseCase\File\Action\FileUploadConfirmUseCase;
use App\Application\UseCase\File\Action\FileUploadDeleteOwnedByUserUseCase;
use App\Application\UseCase\File\Action\FileUploadInitUseCase;
use App\Application\UseCase\Notification\Action\NotificationPreferenceDeleteOwnedByUserUseCase;
use App\Application\UseCase\Task\Action\TaskDeleteOwnedByUserUseCase;
use App\Application\UseCase\Task\Action\TaskUnassignUserUseCase;
use App\Application\UseCase\TaskGroup\Action\TaskGroupDeleteOwnedByUserUseCase;
use App\Application\UseCase\User\Action\UserDeleteUseCase;
use App\Application\UseCase\User\Action\UserDeletionCleanupUseCase;
use App\Application\Utils\Collection\BatchUtils;
use App\Tests\DatabaseTestCase;
use App\Tests\Support\TestBed;

final class UserDeletionCleanupUseCaseTest extends DatabaseTestCase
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

        $this->bed->get(UserDeleteUseCase::class)->execute(
            userId: $userId,
            currentUserId: $userId,
        );

        $result = $this->bed->get(UserDeletionCleanupUseCase::class)->execute();
        self::assertSame(1, $result->purgedUsers);

        $this->bed->clear();

        self::assertSame([], $this->bed->userRepository()->listDeletedIdsBatch(BatchUtils::FIRST_CURSOR, 10));
        self::assertNull($this->bed->findUserById($userId));
        self::assertNull($this->bed->findAssetById($asset->id));
        self::assertNull($this->bed->findTaskById($ownedTask->getId()));
        self::assertNull($this->bed->findFileById($file->id));
        self::assertNull($this->bed->findTaskGroupById($ownGroup->id));
        self::assertNull($this->bed->findNotificationPreferences($userId));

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

        $this->bed->get(UserDeleteUseCase::class)->execute(
            userId: $userId,
            currentUserId: $userId,
        );

        $cleanup = new UserDeletionCleanupUseCase(
            userRepository: $this->bed->userRepository(),
            refreshTokenRepository: $this->bed->get(RefreshTokenRepositoryInterface::class),
            taskDeleteOwnedByUserUseCase: new TaskDeleteOwnedByUserUseCase(
                taskRepository: $this->bed->taskRepository(),
                taskLock: $this->bed->get(TaskLockInterface::class),
                taskLifecycleService: $this->bed->get(TaskLifecycleService::class),
                transactionManager: $this->bed->get(TransactionManagerInterface::class),
                batchSize: 1,
                batchJitterMs: 0,
            ),
            taskUnassignUserUseCase: $this->bed->get(TaskUnassignUserUseCase::class),
            assetDeleteOwnedByUserUseCase: $this->bed->get(AssetDeleteOwnedByUserUseCase::class),
            fileDeleteOwnedByUserUseCase: $this->bed->get(FileDeleteOwnedByUserUseCase::class),
            fileUploadDeleteOwnedByUserUseCase: $this->bed->get(FileUploadDeleteOwnedByUserUseCase::class),
            taskGroupDeleteOwnedByUserUseCase: $this->bed->get(TaskGroupDeleteOwnedByUserUseCase::class),
            preferenceDeleteOwnedByUserUseCase: $this->bed->get(NotificationPreferenceDeleteOwnedByUserUseCase::class),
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

    public function testPurgesOwnedUploadSessionsAndFiles(): void
    {
        $user = $this->bed->createUser(email: 'uploads-cleanup@example.com');
        $userId = $user->getId();
        $bytes = TestBed::minimalJpeg();
        $storage = $this->bed->get(FileStorageInterface::class);
        $init = $this->bed->get(FileUploadInitUseCase::class);

        $pending = $init->execute(
            new FileUploadInitModel('pending.jpg', strlen($bytes), 'image/jpeg'),
            $userId,
        );
        $storage->write($pending->key, $bytes);
        $storage->write(FileModel::storageKey($pending->uploadId), $bytes);

        $completed = $init->execute(
            new FileUploadInitModel('completed.jpg', strlen($bytes), 'image/jpeg'),
            $userId,
        );
        $storage->write($completed->key, $bytes);
        $this->bed->get(FileUploadConfirmUseCase::class)->execute($completed->uploadId, $userId);

        $this->bed->get(UserDeleteUseCase::class)->execute(userId: $userId, currentUserId: $userId);
        $result = $this->bed->get(UserDeletionCleanupUseCase::class)->execute();
        self::assertSame(1, $result->purgedUsers);

        $this->bed->clear();
        $uploads = $this->bed->get(FileUploadRepositoryInterface::class);
        self::assertNull($uploads->findById($pending->uploadId));
        self::assertNull($uploads->findById($completed->uploadId));
        self::assertNull($this->bed->findFileById($completed->uploadId));

        self::assertTrue($storage->exists($pending->key));
        self::assertTrue($storage->exists(FileModel::storageKey($pending->uploadId)));
        $this->bed->relayOutbox();
        self::assertFalse($storage->exists($pending->key));
        self::assertFalse($storage->exists(FileModel::storageKey($pending->uploadId)));
        self::assertFalse($storage->exists(FileModel::storageKey($completed->uploadId)));
    }
}
