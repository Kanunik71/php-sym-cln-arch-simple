<?php

declare(strict_types=1);

namespace App\Application\UseCase\Account\Action;

use App\Application\Exception\Account\AccountMemberAlreadyExistsException;
use App\Application\Exception\Account\AccountNotFoundException;
use App\Application\Exception\Account\UnauthorizedAccountAccessException;
use App\Application\Exception\User\UserNotFoundException;
use App\Application\Mapper\Account\AccountViewModelMapper;
use App\Application\Model\Account\AccountMemberModel;
use App\Application\Model\Account\Action\AccountMemberAddModel;
use App\Application\Model\Account\Read\AccountMemberViewModel;
use App\Application\Policy\Account\AccountAccessPolicy;
use App\Application\Port\Account\AccountRepositoryInterface;
use App\Application\Port\Transaction\TransactionManagerInterface;
use App\Application\Port\User\UserLockInterface;
use App\Application\Port\User\UserRepositoryInterface;
use App\Application\Service\Notification\Lifecycle\NotificationPreferenceLifecycleService;
use App\Shared\Utils\UidUtils;

final readonly class AccountMemberAddUseCase
{
    public function __construct(
        private AccountRepositoryInterface $accountRepository,
        private UserRepositoryInterface $userRepository,
        private UserLockInterface $userLock,
        private AccountAccessPolicy $accountAccessPolicy,
        private NotificationPreferenceLifecycleService $preferenceLifecycleService,
        private TransactionManagerInterface $transactionManager,
    ) {
    }

    public function execute(
        AccountMemberAddModel $model,
        string $accountId,
        string $currentUserId,
    ): AccountMemberViewModel {
        $accountId = UidUtils::canonicalString($accountId);
        $this->accountRepository->findById($accountId)
            ?? throw AccountNotFoundException::forResource($accountId);
        $actorMembership = $this->accountRepository->findActiveMembership($currentUserId, $accountId)
            ?? throw AccountNotFoundException::forResource($accountId);

        if (!$this->accountAccessPolicy->canManageMembers($actorMembership->role)) {
            throw UnauthorizedAccountAccessException::create();
        }

        $targetUser = $this->userRepository->findByEmail($model->email)
            ?? throw UserNotFoundException::forPayload($model->email->toString());

        $member = $this->transactionManager->run(function () use ($model, $accountId, $targetUser): AccountMemberModel {
            $this->userLock->lockForUpdateByIds([$targetUser->id])[$targetUser->id]
                ?? throw UserNotFoundException::forPayload($targetUser->email->toString());

            if ($this->accountRepository->findActiveMembership($targetUser->id, $accountId) !== null) {
                throw AccountMemberAlreadyExistsException::create();
            }

            $saved = $this->accountRepository->addMember(
                AccountMemberModel::create($accountId, $targetUser->id, $model->role),
            );
            $this->preferenceLifecycleService->createDefaults($targetUser->id, $accountId);

            return $saved;
        });

        return AccountViewModelMapper::fromMember($member, $targetUser->email->toString());
    }
}
