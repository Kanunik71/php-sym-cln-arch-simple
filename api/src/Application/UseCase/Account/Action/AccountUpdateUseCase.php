<?php

declare(strict_types=1);

namespace App\Application\UseCase\Account\Action;

use App\Application\Exception\Account\AccountNotFoundException;
use App\Application\Exception\Account\UnauthorizedAccountAccessException;
use App\Application\Mapper\Account\AccountViewModelMapper;
use App\Application\Model\Account\AccountModel;
use App\Application\Model\Account\Action\AccountUpdateModel;
use App\Application\Model\Account\Read\AccountViewModel;
use App\Application\Policy\Account\AccountAccessPolicy;
use App\Application\Port\Account\AccountRepositoryInterface;
use App\Application\Port\Transaction\TransactionManagerInterface;

final readonly class AccountUpdateUseCase
{
    public function __construct(
        private AccountRepositoryInterface $accountRepository,
        private AccountAccessPolicy $accountAccessPolicy,
        private TransactionManagerInterface $transactionManager,
    ) {
    }

    public function execute(AccountUpdateModel $model, string $accountId, string $currentUserId): AccountViewModel
    {
        $account = $this->accountRepository->findById($accountId)
            ?? throw AccountNotFoundException::forResource($accountId);
        $membership = $this->accountRepository->findActiveMembership($currentUserId, $accountId)
            ?? throw AccountNotFoundException::forResource($accountId);

        if (!$this->accountAccessPolicy->canUpdate($membership->role)) {
            throw UnauthorizedAccountAccessException::create();
        }

        $updated = $this->transactionManager->run(
            fn (): AccountModel => $this->accountRepository->save(
                $account->withName($model->name->toString()),
            ),
        );

        return AccountViewModelMapper::fromModel($updated, $membership->role);
    }
}
