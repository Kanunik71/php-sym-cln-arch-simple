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
use App\Application\Port\Transaction\TransactionManagerInterface;
use App\Application\Port\User\UserAvatarLinkInterface;
use App\Application\Port\User\UserLockInterface;
use App\Application\Port\User\UserRepositoryInterface;
use App\Application\Service\File\Lifecycle\FileAssignmentService;
use App\Application\Service\File\Lifecycle\StoragePurgeService;
use App\Shared\Utils\UidUtils;

final readonly class UserDeleteUseCase
{
    public function __construct(
        private UserAccessPolicy $userAccessPolicy,
        private UserRepositoryInterface $userRepository,
        private AccountRepositoryInterface $accountRepository,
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
            // Stages follow the row lock order: users -> refresh_tokens ->
            // user_notification_preferences -> file_uploads -> accounts ->
            // account_users -> task_users. The user is locked FOR UPDATE before
            // owned accounts are read, so an owned account created concurrently
            // (AccountCreateUseCase holds FOR KEY SHARE until commit) is included.
            // A deadlock retry re-reads everything inside this closure.
            $user = $this->userLock->lockForUpdateByIds([$userId])[$userId]
                ?? throw UserNotFoundException::forResource($userId);
            $ownedAccounts = $this->accountRepository->listOwnedByUserId($user->id);

            foreach ($ownedAccounts as $account) {
                $this->userRepository->clearLastAccountIdByAccountId($account->id);
            }
            $this->userAvatarLink->clearByFileIds($user->getFileIds());
            $this->fileAssignmentService->detach($user->getFileIds());

            foreach ($ownedAccounts as $account) {
                $this->refreshTokenRepository->deleteAllForAccount($account->id);
            }
            $this->refreshTokenRepository->deleteAllForUser($user->id);

            foreach ($ownedAccounts as $account) {
                $this->notificationPreferenceRepository->deleteAllForAccount($account->id);
            }
            $this->notificationPreferenceRepository->deleteAllForUser($user->id);

            foreach ($ownedAccounts as $account) {
                $this->storagePurgeService->deleteUploadsByAccountId($account->id);
            }
            $this->storagePurgeService->deleteUploadsByOwnerId($user->id);

            foreach ($ownedAccounts as $account) {
                $this->accountRepository->softDelete($account);
            }

            foreach ($ownedAccounts as $account) {
                $this->accountRepository->deleteAllMembersByAccountId($account->id);
            }
            $this->accountRepository->deleteMembershipsByUserId($user->id);

            $this->taskRepository->deleteUsersByUserId($user->id);

            $this->userRepository->delete($user);
        });
    }
}
