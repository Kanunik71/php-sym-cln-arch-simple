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

    public function create(UserModel $user): UserLoginSuccessModel
    {
        $refreshToken = $this->refreshTokenService->create($user->id);

        return $this->build($user, $refreshToken->token);
    }

    public function build(UserModel $user, string $refreshToken): UserLoginSuccessModel
    {
        return new UserLoginSuccessModel(
            token: $this->tokenProvider->generateToken($user->id, $user->email->toString()),
            refreshToken: $refreshToken,
            tokenType: 'Bearer',
            expiresIn: $this->accessTtl,
        );
    }
}
