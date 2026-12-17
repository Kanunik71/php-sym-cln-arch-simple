<?php

declare(strict_types=1);

namespace App\Application\Service\User\Action;

use App\Application\Exception\User\UserNotFoundException;
use App\Application\Policy\User\UserAccessPolicy;
use App\Application\Port\Auth\RefreshTokenRepositoryInterface;
use App\Application\Port\TransactionManagerInterface;
use App\Application\Port\User\UserRepositoryInterface;

final readonly class UserDeleteService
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
        $user = $this->userRepository->findById($userId) ?? throw UserNotFoundException::forResource($userId);

        $this->userAccessPolicy->assertSelfAccess($userId, $currentUserId);

        $this->transactionManager->run(
            function () use ($userId): void {
                $user = $this->userRepository->lockForUpdateByIds([$userId])[$userId]
                    ?? throw UserNotFoundException::forResource($userId);

                $this->refreshTokenRepository->deleteAllForUser($userId);
                $this->userRepository->delete($user);
            },
        );
    }
}
