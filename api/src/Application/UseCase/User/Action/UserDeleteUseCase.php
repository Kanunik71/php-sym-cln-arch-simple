<?php

declare(strict_types=1);

namespace App\Application\UseCase\User\Action;

use App\Application\Exception\User\UnauthorizedUserAccessException;
use App\Application\Exception\User\UserNotFoundException;
use App\Application\Policy\User\UserAccessPolicy;
use App\Application\Port\Auth\RefreshTokenRepositoryInterface;
use App\Application\Port\TransactionManagerInterface;
use App\Application\Port\User\UserAvatarLinkInterface;
use App\Application\Port\User\UserRepositoryInterface;

final readonly class UserDeleteUseCase
{
    public function __construct(
        private UserAccessPolicy $userAccessPolicy,
        private UserRepositoryInterface $userRepository,
        private RefreshTokenRepositoryInterface $refreshTokenRepository,
        private UserAvatarLinkInterface $userAvatarLink,
        private TransactionManagerInterface $transactionManager,
    ) {
    }

    public function execute(string $userId, string $currentUserId): void
    {
        if (!$this->userAccessPolicy->isSelf($userId, $currentUserId)) {
            throw UnauthorizedUserAccessException::create();
        }

        $user = $this->userRepository->findById($userId) ?? throw UserNotFoundException::forResource($userId);

        $this->transactionManager->run(
            function () use ($user): void {
                $this->userAvatarLink->clearByFileIds($user->getFileIds());
                $this->refreshTokenRepository->deleteAllForUser($user->id);
                $this->userRepository->delete($user);
            },
        );
    }
}
