<?php

declare(strict_types=1);

namespace App\Application\UseCase\User\Action;

use App\Application\Exception\User\UserNotFoundException;
use App\Application\Policy\User\UserAccessPolicy;
use App\Application\Port\Auth\RefreshTokenRepositoryInterface;
use App\Application\Port\TransactionManagerInterface;
use App\Application\Port\User\UserRepositoryInterface;

final readonly class UserDeleteUseCase
{
    public function __construct(
        private UserAccessPolicy $userAccessPolicy,
        private UserRepositoryInterface $userRepository,
        private RefreshTokenRepositoryInterface $refreshTokenRepository,
        private TransactionManagerInterface $transactionManager,
    ) {
    }

    public function execute(string $userId, string $currentUserId): void
    {
        $this->userAccessPolicy->assertSelfAccess($userId, $currentUserId);

        $user = $this->userRepository->findById($userId) ?? throw UserNotFoundException::forResource($userId);

        $this->transactionManager->run(
            function () use ($user): void {
                $this->refreshTokenRepository->deleteAllForUser($user->id);
                $this->userRepository->delete($user);
            },
        );
    }
}
