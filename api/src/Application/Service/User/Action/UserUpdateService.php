<?php

declare(strict_types=1);

namespace App\Application\Service\User\Action;

use App\Application\Exception\User\UserNotFoundException;
use App\Application\Mapper\User\UserViewModelMapper;
use App\Application\Model\File\FileStorageChangesModel;
use App\Application\Model\User\Action\UserUpdateModel;
use App\Application\Model\User\Read\UserViewModel;
use App\Application\Model\User\UserModel;
use App\Application\Policy\User\PasswordPolicy;
use App\Application\Policy\User\UpdateUserPolicy;
use App\Application\Port\File\FileDownloadUrlProviderInterface;
use App\Application\Port\PasswordHasherInterface;
use App\Application\Port\TransactionManagerInterface;
use App\Application\Port\User\UserRepositoryInterface;
use App\Application\Service\Auth\RefreshTokenService;
use App\Application\Service\File\Lifecycle\FileLifecycleService;
use App\Application\Service\User\Lifecycle\UserLifecycleService;
use App\Application\ValueObject\Common\EmailVo;
use App\Application\ValueObject\Common\PhoneVo;

final readonly class UserUpdateService
{
    public function __construct(
        private UpdateUserPolicy $updateUserPolicy,
        private PasswordPolicy $passwordPolicy,
        private UserRepositoryInterface $userRepository,
        private PasswordHasherInterface $passwordHasher,
        private FileLifecycleService $fileLifecycleService,
        private FileDownloadUrlProviderInterface $fileDownloadUrlProvider,
        private UserLifecycleService $userLifecycleService,
        private RefreshTokenService $refreshTokenService,
        private TransactionManagerInterface $transactionManager,
    ) {
    }

    public function execute(UserUpdateModel $model, string $userId, string $currentUserId): UserViewModel
    {
        $user = $this->userRepository->findById($userId) ?? throw UserNotFoundException::forResource($userId);

        $this->updateUserPolicy->assertCanUpdate($userId, $currentUserId);

        $email = new EmailVo($model->email);

        $this->updateUserPolicy->assertEmailAvailable(
            $email,
            !$email->equals($user->email) && $this->userRepository->existsByEmail($email),
        );

        if ($model->password !== null) {
            $this->passwordPolicy->assertValid($model->password);
        }

        $passwordHash = $model->password !== null
            ? $this->passwordHasher->hash($model->password)
            : $user->passwordHash;

        if ($model->avatarFileId !== null) {
            $this->fileLifecycleService->assertFilesExist([$model->avatarFileId]);
        }

        $profile = $user->withProfile(
            fname: $model->fname,
            lname: $model->lname,
            email: $email,
            passwordHash: $passwordHash,
            city: $model->location?->city,
            avatarFileId: $model->avatarFileId,
            phone: $model->phone !== null ? new PhoneVo($model->phone) : null,
        );

        /**
         * @var array{0: UserModel, 1: FileStorageChangesModel} $result
         */
        $result = $this->transactionManager->run(
            function () use ($profile, $model, $user, $userId): array {
                $updated = $this->userRepository->save($profile);

                if ($model->password !== null) {
                    $this->refreshTokenService->revokeAllForUser($userId);
                }

                $changes = $this->fileLifecycleService->syncFileIds(
                    $user->getAllFileIds(),
                    $updated->getAllFileIds(),
                    $userId,
                );

                return [$updated, $changes];
            },
        );
        [$updatedUser, $changes] = $result;

        $this->fileLifecycleService->applyChanges($changes);

        $this->userLifecycleService->afterUserPersisted($updatedUser, created: false);

        return UserViewModelMapper::fromModel($updatedUser, $this->fileDownloadUrlProvider);
    }
}
