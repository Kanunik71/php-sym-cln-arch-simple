<?php

declare(strict_types=1);

namespace App\Application\UseCase\Account\Action;

use App\Application\Exception\Account\AccountNotFoundException;
use App\Application\Exception\Account\UnauthorizedAccountAccessException;
use App\Application\Policy\Account\AccountAccessPolicy;
use App\Application\Port\Account\AccountRepositoryInterface;
use App\Application\Port\Transaction\TransactionManagerInterface;
use App\Application\Service\Account\Lifecycle\AccountLifecycleService;
use DateTimeImmutable;

final readonly class AccountDeleteUseCase
{
    public function __construct(
        private AccountRepositoryInterface $accountRepository,
        private AccountAccessPolicy $accountAccessPolicy,
        private AccountLifecycleService $accountLifecycleService,
        private TransactionManagerInterface $transactionManager,
    ) {
    }

    public function execute(string $accountId, string $currentUserId): void
    {
        $account = $this->accountRepository->findById($accountId)
            ?? throw AccountNotFoundException::forResource($accountId);
        $membership = $this->accountRepository->findActiveMembership($currentUserId, $accountId)
            ?? throw AccountNotFoundException::forResource($accountId);

        if (!$this->accountAccessPolicy->canDelete($membership->role)) {
            throw UnauthorizedAccountAccessException::create();
        }

        $this->transactionManager->run(function () use ($account): void {
            $this->accountLifecycleService->softDeleteAndDetachAccess($account, new DateTimeImmutable());
        });
    }
}
