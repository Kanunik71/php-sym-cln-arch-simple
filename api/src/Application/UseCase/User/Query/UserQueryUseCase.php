<?php

declare(strict_types=1);

namespace App\Application\UseCase\User\Query;

use App\Application\Exception\User\UserNotFoundException;
use App\Application\Mapper\User\UserViewModelMapper;
use App\Application\Model\User\Read\UserViewModel;
use App\Application\Port\File\FileDownloadUrlProviderInterface;
use App\Application\Port\User\UserRepositoryInterface;

final readonly class UserQueryUseCase
{
    public function __construct(
        private UserRepositoryInterface $userRepository,
        private FileDownloadUrlProviderInterface $fileDownloadUrlProvider,
    ) {
    }

    public function execute(string $userId, string $accountId): UserViewModel
    {
        $user = $this->userRepository->findByIdInAccount($userId, $accountId)
            ?? throw UserNotFoundException::forResource($userId);

        return UserViewModelMapper::fromModel($user, $this->fileDownloadUrlProvider);
    }
}
