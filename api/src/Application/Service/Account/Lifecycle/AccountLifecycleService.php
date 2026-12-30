<?php

declare(strict_types=1);

namespace App\Application\Service\Account\Lifecycle;

use App\Application\Model\Account\AccountModel;
use App\Application\Port\Account\AccountRepositoryInterface;
use App\Application\Port\Auth\RefreshTokenRepositoryInterface;
use App\Application\Port\Notification\NotificationPreferenceRepositoryInterface;
use App\Application\Port\User\UserRepositoryInterface;
use App\Application\Service\File\Lifecycle\StoragePurgeService;
use DateTimeImmutable;

/**
 * Shared account deletion lifecycle: soft-deletes the account and cleans its
 * access-related rows immediately. Business data, task_users, link rows and
 * global avatars are left for retention purge / are account independent.
 */
final readonly class AccountLifecycleService
{
    public function __construct(
        private AccountRepositoryInterface $accountRepository,
        private UserRepositoryInterface $userRepository,
        private RefreshTokenRepositoryInterface $refreshTokenRepository,
        private NotificationPreferenceRepositoryInterface $notificationPreferenceRepository,
        private StoragePurgeService $storagePurgeService,
    ) {
    }

    /**
     * Soft-deletes the account and cleans its access rows in the row lock order:
     * users -> refresh_tokens -> user_notification_preferences -> file_uploads ->
     * accounts -> account_users.
     */
    public function softDeleteAndDetachAccess(AccountModel $account, DateTimeImmutable $now): void
    {
        $this->userRepository->clearLastAccountIdByAccountId($account->id);
        $this->refreshTokenRepository->deleteAllForAccount($account->id);
        $this->notificationPreferenceRepository->deleteAllForAccount($account->id);
        $this->storagePurgeService->deleteUploadsByAccountId($account->id);
        $this->accountRepository->softDelete($account);
        $this->accountRepository->deleteAllMembersByAccountId($account->id);
    }
}
