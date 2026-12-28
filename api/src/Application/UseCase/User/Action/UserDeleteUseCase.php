<?php

declare(strict_types=1);

namespace App\Application\UseCase\User\Action;

use App\Application\Exception\User\UnauthorizedUserAccessException;
use App\Application\Exception\User\UserNotFoundException;
use App\Application\Policy\User\UserAccessPolicy;
use App\Application\Port\Account\AccountRepositoryInterface;
use App\Application\Port\Auth\RefreshTokenRepositoryInterface;
use App\Application\Port\Notification\NotificationPreferenceRepositoryInterface;
use App\Application\Port\Task\TaskRepositoryInterface;
use App\Application\Port\TransactionManagerInterface;
use App\Application\Port\User\UserAvatarLinkInterface;
use App\Application\Port\User\UserLockInterface;
use App\Application\Port\User\UserRepositoryInterface;
use App\Application\Service\Account\Lifecycle\AccountLifecycleService;
use App\Application\Service\File\Lifecycle\FileAssignmentService;
use App\Application\Service\File\Lifecycle\StoragePurgeService;
use App\Shared\Utils\UidUtils;
use DateTimeImmutable;

final readonly class UserDeleteUseCase
{
    public function __construct(
        private UserAccessPolicy $userAccessPolicy,
        private UserRepositoryInterface $userRepository,
        private AccountRepositoryInterface $accountRepository,
        private AccountLifecycleService $accountLifecycleService,
        private RefreshTokenRepositoryInterface $refreshTokenRepository,
        private NotificationPreferenceRepositoryInterface $notificationPreferenceRepository,
        private StoragePurgeService $storagePurgeService,
        private TaskRepositoryInterface $taskRepository,
        private UserAvatarLinkInterface $userAvatarLink,
        private FileAssignmentService $fileAssignmentService,
        private UserLockInterface $userLock,
        private TransactionManagerInterface $transactionManager,
    ) {
    }

    public function execute(string $userId, string $currentUserId, string $accountId): void
    {
        $userId = UidUtils::canonicalString($userId);
        $currentUserId = UidUtils::canonicalString($currentUserId);
        if (!$this->userAccessPolicy->isSelf($userId, $currentUserId)) {
            throw UnauthorizedUserAccessException::create();
        }

        $this->transactionManager->run(function () use ($userId): void {
            $user = $this->userLock->lockForUpdateByIds([$userId])[$userId]
                ?? throw UserNotFoundException::forResource($userId);
            $ownedAccounts = $this->accountRepository->listOwnedByUserId($user->id);
            $now = new DateTimeImmutable();

            $this->userAvatarLink->clearByFileIds($user->getFileIds());
            $this->fileAssignmentService->detach($user->getFileIds());
            $this->refreshTokenRepository->deleteAllForUser($user->id);
            $this->notificationPreferenceRepository->deleteAllForUser($user->id);
            $this->taskRepository->deleteUsersByUserId($user->id);
            $this->accountRepository->deleteMembershipsByUserId($user->id);
            $this->storagePurgeService->deleteUploadsByOwnerId($user->id);

            foreach ($ownedAccounts as $account) {
                $this->accountLifecycleService->softDeleteAndDetachAccess($account, $now);
            }

            $this->userRepository->delete($user);
        });
    }
}
