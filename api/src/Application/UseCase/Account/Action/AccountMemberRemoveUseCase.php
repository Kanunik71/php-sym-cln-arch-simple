<?php

declare(strict_types=1);

namespace App\Application\UseCase\Account\Action;

use App\Application\Enum\Account\AccountRoleEnum;
use App\Application\Exception\Account\AccountMemberNotFoundException;
use App\Application\Exception\Account\AccountNotFoundException;
use App\Application\Exception\Account\AccountOwnerCannotBeRemovedException;
use App\Application\Exception\Account\UnauthorizedAccountAccessException;
use App\Application\Policy\Account\AccountAccessPolicy;
use App\Application\Port\Account\AccountRepositoryInterface;
use App\Application\Port\Auth\RefreshTokenRepositoryInterface;
use App\Application\Port\Notification\NotificationPreferenceRepositoryInterface;
use App\Application\Port\Task\TaskRepositoryInterface;
use App\Application\Port\TransactionManagerInterface;
use App\Application\Port\User\UserRepositoryInterface;
use App\Application\Service\File\Lifecycle\StoragePurgeService;
use App\Shared\Utils\UidUtils;

final readonly class AccountMemberRemoveUseCase
{
    public function __construct(
        private AccountRepositoryInterface $accountRepository,
        private UserRepositoryInterface $userRepository,
        private AccountAccessPolicy $accountAccessPolicy,
        private RefreshTokenRepositoryInterface $refreshTokenRepository,
        private NotificationPreferenceRepositoryInterface $notificationPreferenceRepository,
        private StoragePurgeService $storagePurgeService,
        private TaskRepositoryInterface $taskRepository,
        private TransactionManagerInterface $transactionManager,
    ) {
    }

    public function execute(string $accountId, string $targetUserId, string $currentUserId): void
    {
        $accountId = UidUtils::canonicalString($accountId);
        $this->accountRepository->findById($accountId)
            ?? throw AccountNotFoundException::forResource($accountId);
        $actorMembership = $this->accountRepository->findActiveMembership($currentUserId, $accountId)
            ?? throw AccountNotFoundException::forResource($accountId);

        if (!$this->accountAccessPolicy->canManageMembers($actorMembership->role)) {
            throw UnauthorizedAccountAccessException::create();
        }

        $targetMembership = $this->accountRepository->findActiveMembership($targetUserId, $accountId)
            ?? throw AccountMemberNotFoundException::forResource($targetUserId);

        if (!$this->accountAccessPolicy->canRemoveMember($actorMembership->role, $targetMembership->role)) {
            if ($targetMembership->role === AccountRoleEnum::Owner) {
                throw AccountOwnerCannotBeRemovedException::create();
            }

            throw UnauthorizedAccountAccessException::create();
        }

        $targetUser = $this->userRepository->findById($targetUserId);

        $this->transactionManager->run(function () use ($accountId, $targetUserId, $targetUser): void {
            $this->accountRepository->removeMember($accountId, $targetUserId);
            $this->notificationPreferenceRepository->deleteByOwnerIdAndAccountId($targetUserId, $accountId);
            $this->refreshTokenRepository->deleteAllForUserAndAccount($targetUserId, $accountId);
            $this->storagePurgeService->deleteUploadsByOwnerIdAndAccountId($targetUserId, $accountId);
            $this->taskRepository->deleteUsersByUserIdAndAccountId($targetUserId, $accountId);

            if ($targetUser !== null && $targetUser->lastAccountId === $accountId) {
                $this->userRepository->updateLastAccountId($targetUserId, null);
            }
        });
    }
}
