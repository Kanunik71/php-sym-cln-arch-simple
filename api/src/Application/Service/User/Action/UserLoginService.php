<?php

declare(strict_types=1);

namespace App\Application\Service\User\Action;

use App\Application\Exception\User\InvalidCredentialsException;
use App\Application\Model\User\Action\UserLoginModel;
use App\Application\Model\User\Read\UserLoginResponseModel;
use App\Application\Port\PasswordHasherInterface;
use App\Application\Port\TransactionManagerInterface;
use App\Application\Port\User\UserRepositoryInterface;
use App\Application\Service\Auth\UserTokenPairService;
use App\Application\ValueObject\Common\EmailVo;

final readonly class UserLoginService
{
    public function __construct(
        private UserRepositoryInterface $userRepository,
        private PasswordHasherInterface $passwordHasher,
        private UserTokenPairService $userTokenPairService,
        private TransactionManagerInterface $transactionManager,
    ) {
    }

    public function execute(UserLoginModel $model): UserLoginResponseModel
    {
        $user = $this->userRepository->findByEmail(new EmailVo($model->email));

        if ($user === null || !$this->passwordHasher->verify($model->password, $user->passwordHash)) {
            throw InvalidCredentialsException::create();
        }

        return $this->transactionManager->run(
            fn (): UserLoginResponseModel => $this->userTokenPairService->issue($user),
        );
    }
}
