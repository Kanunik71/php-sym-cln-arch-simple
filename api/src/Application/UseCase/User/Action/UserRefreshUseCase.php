<?php

declare(strict_types=1);

namespace App\Application\UseCase\User\Action;

use App\Application\Exception\Auth\InvalidRefreshTokenException;
use App\Application\Model\Auth\RefreshTokenCreatedModel;
use App\Application\Model\User\Action\UserRefreshModel;
use App\Application\Model\User\Read\UserLoginSuccessModel;
use App\Application\Model\User\UserModel;
use App\Application\Port\Account\AccountRepositoryInterface;
use App\Application\Port\Transaction\TransactionManagerInterface;
use App\Application\Port\User\UserRepositoryInterface;
use App\Application\Service\Auth\RefreshTokenService;
use App\Application\Service\Auth\UserTokenPairService;
use DateTimeImmutable;

final readonly class UserRefreshUseCase
{
    public function __construct(
        private RefreshTokenService $refreshTokenService,
        private UserRepositoryInterface $userRepository,
        private AccountRepositoryInterface $accountRepository,
        private UserTokenPairService $userTokenPairService,
        private TransactionManagerInterface $transactionManager,
    ) {
    }

    public function execute(UserRefreshModel $model): UserLoginSuccessModel
    {
        /** @var array{0: ?UserModel, 1: ?RefreshTokenCreatedModel} $result */
        $result = $this->transactionManager->run(function () use ($model): array {
            $stored = $this->refreshTokenService->findByPlainToken($model->refreshToken);

            if ($stored === null) {
                return [null, null];
            }

            $now = new DateTimeImmutable();

            if ($stored->isRevoked()) {
                $this->refreshTokenService->revokeFamily($stored->familyId);

                return [null, null];
            }

            if (!$stored->isActive($now)) {
                return [null, null];
            }

            $user = $this->userRepository->findById($stored->userId);
            $valid = $user !== null && $stored->accountId === $user->lastAccountId;

            if ($valid && $stored->accountId !== null) {
                $valid = $this->accountRepository->findActiveMembership($user->id, $stored->accountId) !== null;
            }

            if (!$valid || $user === null) {
                $this->refreshTokenService->revokeFamily($stored->familyId);

                return [null, null];
            }

            return [$user, $this->refreshTokenService->issueRotated($stored)];
        });

        [$user, $created] = $result;

        if ($user === null || $created === null) {
            throw InvalidRefreshTokenException::create();
        }

        return $this->userTokenPairService->build($user, $created->token, $created->accountId);
    }
}
