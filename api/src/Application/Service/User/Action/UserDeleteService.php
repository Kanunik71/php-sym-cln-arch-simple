<?php

declare(strict_types=1);

namespace App\Application\Service\User\Action;

use App\Application\Exception\User\UserNotFoundException;
use App\Application\Model\User\UserModel;
use App\Application\Policy\User\UserAccessPolicy;
use App\Application\Port\Asset\AssetRepositoryInterface;
use App\Application\Port\Auth\RefreshTokenRepositoryInterface;
use App\Application\Port\File\FileRepositoryInterface;
use App\Application\Port\Notification\NotificationPreferenceRepositoryInterface;
use App\Application\Port\Task\TaskRepositoryInterface;
use App\Application\Port\TaskGroup\TaskGroupRepositoryInterface;
use App\Application\Port\TransactionManagerInterface;
use App\Application\Port\User\UserRepositoryInterface;
use App\Application\Service\Asset\Lifecycle\AssetLifecycleService;
use App\Application\Service\File\Lifecycle\FileLifecycleService;
use App\Application\Service\Task\Action\TaskDeleteService;
use App\Application\Service\Task\Lifecycle\TaskUserListService;

final readonly class UserDeleteService
{
    public function __construct(
        private UserAccessPolicy $userAccessPolicy,
        private UserRepositoryInterface $userRepository,
        private AssetRepositoryInterface $assetRepository,
        private TaskRepositoryInterface $taskRepository,
        private TaskGroupRepositoryInterface $taskGroupRepository,
        private NotificationPreferenceRepositoryInterface $preferenceRepository,
        private RefreshTokenRepositoryInterface $refreshTokenRepository,
        private FileRepositoryInterface $fileRepository,
        private AssetLifecycleService $assetLifecycleService,
        private FileLifecycleService $fileLifecycleService,
        private TaskDeleteService $deleteTask,
        private TransactionManagerInterface $transactionManager,
    ) {
    }

    public function execute(string $userId, string $currentUserId): void
    {
        $user = $this->userRepository->findById($userId) ?? throw UserNotFoundException::forResource($userId);

        $this->userAccessPolicy->assertSelfAccess($userId, $currentUserId);

        $this->transactionManager->run(
            function () use ($userId): void {
                $user = $this->userRepository->lockForUpdateByIds([$userId])[$userId]
                    ?? throw UserNotFoundException::forResource($userId);

                $this->deleteDatabaseRecords($userId, $user);
            },
        );
    }

    private function deleteDatabaseRecords(string $userId, UserModel $user): void
    {
        $deletedTaskIds = [];

        foreach ($this->taskRepository->listByOwnerId($userId) as $ownedTask) {
            $deletedTaskIds[$ownedTask->id] = true;
            $this->deleteTask->execute(taskId: $ownedTask->id, userId: $userId);
        }

        foreach ($this->taskRepository->listByUserId($userId) as $task) {
            if (isset($deletedTaskIds[$task->id])) {
                continue;
            }

            $lockedTask = $this->taskRepository->lockForUpdateByIds([$task->id])[$task->id] ?? null;

            if ($lockedTask === null) {
                continue;
            }

            $users = TaskUserListService::unassign(
                $this->taskRepository->listUsers($lockedTask->id),
                $userId,
            );
            $this->taskRepository->save($lockedTask, $users);
        }

        foreach ($this->assetRepository->listByOwnerId($userId) as $asset) {
            $this->assetLifecycleService->deleteRecords($asset);
        }

        foreach ($this->preferenceRepository->listByOwnerId($userId) as $preference) {
            $this->preferenceRepository->delete($preference);
        }

        foreach ($this->fileRepository->listByOwnerId($userId) as $file) {
            $this->fileLifecycleService->deleteRecords(
                [$file->id],
                excludeOwnerId: $userId,
                excludeUserId: $userId,
            );
        }

        $this->taskGroupRepository->deleteByOwnerId($userId);

        $this->refreshTokenRepository->deleteAllForUser($userId);
        $this->userRepository->delete($user);
    }
}
