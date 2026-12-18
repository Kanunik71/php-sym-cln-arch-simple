<?php

declare(strict_types=1);

namespace App\Application\UseCase\User\Action;

use App\Application\Exception\User\InvalidCredentialsException;
use App\Application\Model\User\Action\UserLoginModel;
use App\Application\Model\User\Read\UserLoginSuccessModel;
use App\Application\Port\PasswordHasherInterface;
use App\Application\Port\TransactionManagerInterface;
use App\Application\Port\User\UserRepositoryInterface;
use App\Application\Service\Auth\UserTokenPairService;

final readonly class UserLoginUseCase
{
    public function __construct(
        private UserRepositoryInterface $userRepository,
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

        return $this->transactionManager->run(
            fn (): UserLoginSuccessModel => $this->userTokenPairService->create($user),
        );
    }
}
