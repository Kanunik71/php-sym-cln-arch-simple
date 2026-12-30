<?php

declare(strict_types=1);

namespace App\Application\UseCase\Account\Action;

use App\Application\Enum\Account\AccountRoleEnum;
use App\Application\Exception\User\InvalidCredentialsException;
use App\Application\Mapper\Account\AccountViewModelMapper;
use App\Application\Model\Account\AccountMemberModel;
use App\Application\Model\Account\AccountModel;
use App\Application\Model\Account\Action\AccountCreateModel;
use App\Application\Model\Account\Read\AccountViewModel;
use App\Application\Port\Account\AccountRepositoryInterface;
use App\Application\Port\Transaction\TransactionManagerInterface;
use App\Application\Port\User\UserLockInterface;
use App\Application\Service\Notification\Lifecycle\NotificationPreferenceLifecycleService;

final readonly class AccountCreateUseCase
{
    public function __construct(
        private AccountRepositoryInterface $accountRepository,
        private NotificationPreferenceLifecycleService $preferenceLifecycleService,
        private UserLockInterface $userLock,
        private TransactionManagerInterface $transactionManager,
    ) {
    }

    public function execute(AccountCreateModel $model, string $currentUserId): AccountViewModel
    {
        $account = $this->transactionManager->run(function () use ($model, $currentUserId): AccountModel {
            $this->userLock->lockForKeyShareByIds([$currentUserId])[$currentUserId]
                ?? throw InvalidCredentialsException::create();

            $saved = $this->accountRepository->save(AccountModel::create($model->name->toString(), $currentUserId));
            $this->accountRepository->addMember(AccountMemberModel::create(
                $saved->id,
                $currentUserId,
                AccountRoleEnum::Owner,
            ));
            $this->preferenceLifecycleService->createDefaults($currentUserId, $saved->id);

            return $saved;
        });

        return AccountViewModelMapper::fromModel($account, AccountRoleEnum::Owner);
    }
}
