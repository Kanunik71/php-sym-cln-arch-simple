<?php

declare(strict_types=1);

namespace App\Application\UseCase\User\Action;

use App\Application\Exception\File\FileAlreadyAttachedException;
use App\Application\Exception\File\FileNotFoundException;
use App\Application\Exception\File\UnauthorizedFileAccessException;
use App\Application\Exception\User\UnauthorizedUserAccessException;
use App\Application\Exception\User\UserNotFoundException;
use App\Application\Exception\ValidationException;
use App\Application\Mapper\User\UserViewModelMapper;
use App\Application\Model\File\FileModel;
use App\Application\Model\User\Action\UserUpdateModel;
use App\Application\Model\User\Read\UserViewModel;
use App\Application\Model\User\UserModel;
use App\Application\Policy\User\PasswordPolicy;
use App\Application\Policy\User\UserAccessPolicy;
use App\Application\Port\File\FileDownloadUrlProviderInterface;
use App\Application\Port\File\FileLockInterface;
use App\Application\Port\File\FileRepositoryInterface;
use App\Application\Port\PasswordHasherInterface;
use App\Application\Port\TransactionManagerInterface;
use App\Application\Port\User\UserLockInterface;
use App\Application\Port\User\UserRepositoryInterface;
use App\Application\Service\Auth\RefreshTokenService;
use App\Application\Service\File\Lifecycle\FileAssignmentService;
use App\Application\Service\User\Lifecycle\UserLifecycleService;
use App\Shared\Utils\UidUtils;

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
        private FileRepositoryInterface $fileRepository,
        private FileLockInterface $fileLock,
        private TransactionManagerInterface $transactionManager,
    ) {
    }

    /**
     * PUT replaces the whole profile: every field of the model is the new actual value.
     */
    public function execute(
        UserUpdateModel $model,
        string $userId,
        string $currentUserId,
        string $accountId,
    ): UserViewModel {
        $userId = UidUtils::canonicalString($userId);
        $currentUserId = UidUtils::canonicalString($currentUserId);
        if (!$this->userAccessPolicy->isSelf($userId, $currentUserId)) {
            throw UnauthorizedUserAccessException::create();
        }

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

        $profile = $user->withProfile(
            fname: $model->fname,
            lname: $model->lname,
            email: $user->email,
            passwordHash: $passwordHash ?? $user->passwordHash,
            city: $model->location?->city,
            avatarFileId: $model->avatarFileId,
            phone: $model->phone,
        );

        $newAvatarId = $model->avatarFileId;
        $oldAvatarIds = $user->avatarFileId !== null ? [$user->avatarFileId] : [];

        $updatedUser = $this->transactionManager->run(
            function () use ($profile, $userId, $changePassword, $newAvatarId, $oldAvatarIds, $accountId): UserModel {
                $this->userLock->lockForUpdateByIds([$userId])[$userId]
                    ?? throw UserNotFoundException::forResource($userId);

                if ($newAvatarId !== null) {
                    $locked = $this->fileLock->lockForUpdateByIds([$newAvatarId]);
                    $file = $locked[$newAvatarId] ?? throw FileNotFoundException::forPayload($newAvatarId);

                    if ($file->ownerId !== $userId) {
                        throw UnauthorizedFileAccessException::forPayload($newAvatarId, $userId);
                    }

                    if (!$file->isGlobal() && $file->accountId !== $accountId) {
                        throw FileNotFoundException::forPayload($newAvatarId);
                    }

                    if ($this->fileRepository->isAttachedToAsset($newAvatarId)) {
                        throw FileAlreadyAttachedException::create();
                    }

                    $this->promoteGlobalPermanent($file);
                }

                $saved = $this->userRepository->update($profile);

                if ($changePassword) {
                    $this->refreshTokenService->revokeAllForUser($userId);
                }

                $removedAvatarIds = array_values(array_diff($oldAvatarIds, $newAvatarId !== null ? [$newAvatarId] : []));
                $this->fileAssignmentService->detach($removedAvatarIds);

                $this->userLifecycleService->afterUserPersisted($saved, created: false, accountId: $accountId);

                return $saved;
            },
        );

        return UserViewModelMapper::fromModel($updatedUser, $this->fileDownloadUrlProvider);
    }

    private function promoteGlobalPermanent(FileModel $file): void
    {
        if (!$file->isTemporary() && $file->isGlobal()) {
            return;
        }

        $this->fileRepository->update($file->asGlobalPermanent());
    }
}
