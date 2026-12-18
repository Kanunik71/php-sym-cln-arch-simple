<?php

declare(strict_types=1);

namespace App\Application\UseCase\User\Action;

use App\Application\Exception\Auth\InvalidRefreshTokenException;
use App\Application\Model\Auth\RefreshTokenCreatedModel;
use App\Application\Model\User\Action\UserRefreshModel;
use App\Application\Model\User\Read\UserLoginSuccessModel;
use App\Application\Port\TransactionManagerInterface;
use App\Application\Port\User\UserRepositoryInterface;
use App\Application\Service\Auth\RefreshTokenService;
use App\Application\Service\Auth\UserTokenPairService;

final readonly class UserRefreshUseCase
{
    public function __construct(
        private RefreshTokenService $refreshTokenService,
        private UserRepositoryInterface $userRepository,
        private UserTokenPairService $userTokenPairService,
        private TransactionManagerInterface $transactionManager,
    ) {
    }

    public function execute(UserRefreshModel $model): UserLoginSuccessModel
    {
        $created = $this->transactionManager->run(
            fn (): ?RefreshTokenCreatedModel => $this->refreshTokenService->rotate($model->refreshToken),
        );

        if ($created === null) {
            throw InvalidRefreshTokenException::create();
        }

        $user = $this->userRepository->findById($created->userId);

        if ($user === null) {
            throw InvalidRefreshTokenException::create();
        }

        return $this->userTokenPairService->build($user, $created->token);
    }
}
