<?php

declare(strict_types=1);

namespace App\Application\Service\Auth;

use App\Application\Model\User\Read\UserLoginSuccessModel;
use App\Application\Model\User\UserModel;
use App\Application\Port\Security\TokenProviderInterface;

final readonly class UserTokenPairService
{
    public function __construct(
        private TokenProviderInterface $tokenProvider,
        private RefreshTokenService $refreshTokenService,
        private int $accessTtl,
    ) {
    }

    public function create(UserModel $user, ?string $accountId): UserLoginSuccessModel
    {
        $refreshToken = $this->refreshTokenService->create($user->id, $accountId);

        return $this->build($user, $refreshToken->token, $accountId);
    }

    public function build(UserModel $user, string $refreshToken, ?string $accountId): UserLoginSuccessModel
    {
        return new UserLoginSuccessModel(
            token: $this->tokenProvider->generateToken($user->id, $user->email->toString(), $accountId),
            refreshToken: $refreshToken,
            accountId: $accountId,
            tokenType: 'Bearer',
            expiresIn: $this->accessTtl,
        );
    }
}
