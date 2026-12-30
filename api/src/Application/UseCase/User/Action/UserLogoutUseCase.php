<?php

declare(strict_types=1);

namespace App\Application\UseCase\User\Action;

use App\Application\Model\User\Action\UserLogoutModel;
use App\Application\Port\Transaction\TransactionManagerInterface;
use App\Application\Service\Auth\RefreshTokenService;

final readonly class UserLogoutUseCase
{
    public function __construct(
        private RefreshTokenService $refreshTokenService,
        private TransactionManagerInterface $transactionManager,
    ) {
    }

    public function execute(UserLogoutModel $model): void
    {
        $this->transactionManager->run(
            function () use ($model): void {
                $this->refreshTokenService->revoke($model->refreshToken);
            },
        );
    }
}
