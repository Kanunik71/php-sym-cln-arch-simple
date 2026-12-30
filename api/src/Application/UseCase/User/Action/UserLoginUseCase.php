<?php

declare(strict_types=1);

namespace App\Application\UseCase\User\Action;

use App\Application\Exception\Account\AccountNotFoundException;
use App\Application\Exception\User\InvalidCredentialsException;
use App\Application\Model\User\Action\UserLoginModel;
use App\Application\Model\User\Read\UserLoginSuccessModel;
use App\Application\Port\Account\AccountRepositoryInterface;
use App\Application\Port\Security\PasswordHasherInterface;
use App\Application\Port\Transaction\TransactionManagerInterface;
use App\Application\Port\User\UserRepositoryInterface;
use App\Application\Service\Auth\UserTokenPairService;
use App\Shared\Utils\UidUtils;

final readonly class UserLoginUseCase
{
    public function __construct(
        private UserRepositoryInterface $userRepository,
        private AccountRepositoryInterface $accountRepository,
        private PasswordHasherInterface $passwordHasher,
        private UserTokenPairService $userTokenPairService,
        private TransactionManagerInterface $transactionManager,
    ) {
    }

    public function execute(UserLoginModel $model): UserLoginSuccessModel
    {
        $user = $this->userRepository->findByEmail($model->email);

        if ($user === null || !$this->passwordHasher->verify($model->password, $user->passwordHash)) {
            throw InvalidCredentialsException::create();
        }

        $accountId = $this->resolveAccountId($user->id, $user->lastAccountId, $model->accountId);

        return $this->transactionManager->run(function () use ($user, $accountId): UserLoginSuccessModel {
            $this->userRepository->updateLastAccountId($user->id, $accountId);

            return $this->userTokenPairService->create($user, $accountId);
        });
    }

    private function resolveAccountId(string $userId, ?string $lastAccountId, ?string $requestedAccountId): ?string
    {
        if ($requestedAccountId !== null) {
            $requestedAccountId = UidUtils::canonicalString($requestedAccountId);
            $this->accountRepository->findActiveMembership($userId, $requestedAccountId)
                ?? throw AccountNotFoundException::forResource($requestedAccountId);

            return $requestedAccountId;
        }

        if ($lastAccountId !== null
            && $this->accountRepository->findActiveMembership($userId, $lastAccountId) !== null
        ) {
            return $lastAccountId;
        }

        return null;
    }
}
