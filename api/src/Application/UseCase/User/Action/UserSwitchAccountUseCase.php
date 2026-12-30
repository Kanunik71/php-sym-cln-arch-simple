<?php

declare(strict_types=1);

namespace App\Application\UseCase\User\Action;

use App\Application\Exception\Account\AccountNotFoundException;
use App\Application\Exception\User\InvalidCredentialsException;
use App\Application\Model\User\Action\UserSwitchAccountModel;
use App\Application\Model\User\Read\UserLoginSuccessModel;
use App\Application\Port\Account\AccountRepositoryInterface;
use App\Application\Port\Transaction\TransactionManagerInterface;
use App\Application\Port\User\UserRepositoryInterface;
use App\Application\Service\Auth\UserTokenPairService;
use App\Shared\Utils\UidUtils;

final readonly class UserSwitchAccountUseCase
{
    public function __construct(
        private AccountRepositoryInterface $accountRepository,
        private UserRepositoryInterface $userRepository,
        private UserTokenPairService $userTokenPairService,
        private TransactionManagerInterface $transactionManager,
    ) {
    }

    public function execute(UserSwitchAccountModel $model, string $currentUserId): UserLoginSuccessModel
    {
        $accountId = UidUtils::canonicalString($model->accountId);
        $user = $this->userRepository->findById($currentUserId)
            ?? throw InvalidCredentialsException::create();

        $this->accountRepository->findActiveMembership($currentUserId, $accountId)
            ?? throw AccountNotFoundException::forResource($accountId);

        return $this->transactionManager->run(function () use ($user, $accountId): UserLoginSuccessModel {
            $this->userRepository->updateLastAccountId($user->id, $accountId);

            return $this->userTokenPairService->create($user, $accountId);
        });
    }
}
