<?php

declare(strict_types=1);

namespace App\Application\UseCase\User\Action;

use App\Application\Exception\User\UnauthorizedUserAccessException;
use App\Application\Exception\User\UserNotFoundException;
use App\Application\Exception\ValidationException;
use App\Application\Mapper\User\UserViewModelMapper;
use App\Application\Model\User\Action\UserUpdateModel;
use App\Application\Model\User\Read\UserViewModel;
use App\Application\Model\User\UserModel;
use App\Application\Policy\User\PasswordPolicy;
use App\Application\Policy\User\UserAccessPolicy;
use App\Application\Port\File\FileDownloadUrlProviderInterface;
use App\Application\Port\PasswordHasherInterface;
use App\Application\Port\TransactionManagerInterface;
use App\Application\Port\User\UserLockInterface;
use App\Application\Port\User\UserRepositoryInterface;
use App\Application\Service\Auth\RefreshTokenService;
use App\Application\Service\File\Lifecycle\FileAssignmentService;
use App\Application\Service\User\Lifecycle\UserLifecycleService;

final readonly class UserUpdateUseCase
{
    public function __construct(
        private UserAccessPolicy $userAccessPolicy,
        private PasswordPolicy $passwordPolicy,
        private UserRepositoryInterface $userRepository,
        private UserLockInterface $userLock,
        private PasswordHasherInterface $passwordHasher,
        private FileDownloadUrlProviderInterface $fileDownloadUrlProvider,
        private UserLifecycleService $userLifecycleService,
        private RefreshTokenService $refreshTokenService,
        private FileAssignmentService $fileAssignmentService,
        private TransactionManagerInterface $transactionManager,
    ) {
    }

    /**
     * PUT replaces the whole profile: every field of the model is the new actual value.
     */
    public function execute(UserUpdateModel $model, string $userId, string $currentUserId): UserViewModel
    {
        if (!$this->userAccessPolicy->isSelf($userId, $currentUserId)) {
            throw UnauthorizedUserAccessException::create();
        }

        // PREPARE: no locks, checks on immutable facts.
        $user = $this->userRepository->findById($userId)
            ?? throw UserNotFoundException::forResource($userId);

        $changePassword = $model->changePassword();
        $passwordHash = null;

        if ($changePassword) {
            $passwordError = $this->passwordPolicy->validate($model->password ?? '');
            if ($passwordError !== null) {
                throw new ValidationException($passwordError);
            }

            $passwordHash = $this->passwordHasher->hash($model->password ?? '');
        }

        // Email is immutable after registration: copied from the loaded row.
        $profile = $user->withProfile(
            fname: $model->fname,
            lname: $model->lname,
            email: $user->email,
            passwordHash: $passwordHash ?? $user->passwordHash,
            city: $model->location?->city,
            avatarFileId: $model->avatarFileId,
            phone: $model->phone,
        );

        $fileChanges = $this->fileAssignmentService->diffAndAssert($user->getFileIds(), $model->getFileIds(), $userId);

        // TRANSACTION: writes only.
        $updatedUser = $this->transactionManager->run(
            function () use ($profile, $userId, $changePassword, $fileChanges): UserModel {
                // --- LOCK ---
                // Re-check under the row lock: a concurrent delete (soft delete
                // is an UPDATE on the same row) must not be overwritten.
                $this->userLock->lockForUpdateByIds([$userId])[$userId]
                    ?? throw UserNotFoundException::forResource($userId);

                // --- MUTATE ---
                $saved = $this->userRepository->update($profile);

                if ($changePassword) {
                    $this->refreshTokenService->revokeAllForUser($userId);
                }

                $this->fileAssignmentService->apply($fileChanges);
                $this->userLifecycleService->afterUserPersisted($saved, created: false);

                return $saved;
            },
        );

        return UserViewModelMapper::fromModel($updatedUser, $this->fileDownloadUrlProvider);
    }
}
