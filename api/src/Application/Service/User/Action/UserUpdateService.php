<?php

declare(strict_types=1);

namespace App\Application\Service\User\Action;

use App\Application\Exception\File\FileNotFoundException;
use App\Application\Exception\User\UserNotFoundException;
use App\Application\Mapper\User\UserViewModelMapper;
use App\Application\Model\File\FileModel;
use App\Application\Model\User\Action\UserUpdateModel;
use App\Application\Model\User\Read\UserViewModel;
use App\Application\Model\User\UserModel;
use App\Application\Policy\File\AttachFilePolicy;
use App\Application\Policy\User\PasswordPolicy;
use App\Application\Policy\User\UpdateUserPolicy;
use App\Application\Port\File\FileDownloadUrlProviderInterface;
use App\Application\Port\File\FileRepositoryInterface;
use App\Application\Port\Outbox\OutboxRepositoryInterface;
use App\Application\Port\PasswordHasherInterface;
use App\Application\Port\TransactionManagerInterface;
use App\Application\Port\User\UserRepositoryInterface;
use App\Application\Service\Auth\RefreshTokenService;
use App\Application\Service\User\Lifecycle\UserLifecycleService;

final readonly class UserUpdateService
{
    public function __construct(
        private UpdateUserPolicy $updateUserPolicy,
        private PasswordPolicy $passwordPolicy,
        private AttachFilePolicy $attachFilePolicy,
        private UserRepositoryInterface $userRepository,
        private FileRepositoryInterface $fileRepository,
        private OutboxRepositoryInterface $outboxRepository,
        private PasswordHasherInterface $passwordHasher,
        private FileDownloadUrlProviderInterface $fileDownloadUrlProvider,
        private UserLifecycleService $userLifecycleService,
        private RefreshTokenService $refreshTokenService,
        private TransactionManagerInterface $transactionManager,
    ) {
    }

    public function execute(UserUpdateModel $model, string $userId, string $currentUserId): UserViewModel
    {
        // PREPARE: no DB state, no locks.
        $this->updateUserPolicy->assertCanUpdate($userId, $currentUserId);

        if ($model->password !== null) {
            $this->passwordPolicy->assertValid($model->password);
        }

        $passwordHash = $model->password !== null
            ? $this->passwordHasher->hash($model->password)
            : null;

        $updatedUser = $this->transactionManager->run(
            function () use ($model, $userId, $passwordHash): UserModel {
                // --- user: lock + exists ---
                $user = $this->userRepository->lockForUpdateByIds([$userId])[$userId]
                    ?? throw UserNotFoundException::forResource($userId);

                // --- user: state-dependent checks ---
                $email = $model->email;

                $this->updateUserPolicy->assertEmailAvailable(
                    $email,
                    !$email->equals($user->email) && $this->userRepository->existsByEmail($email),
                );

                // --- files: lock + existence + attach policy + reference check ---
                $profile = $user->withProfile(
                    fname: $model->fname,
                    lname: $model->lname,
                    email: $email,
                    passwordHash: $passwordHash ?? $user->passwordHash,
                    city: $model->location?->city,
                    avatarFileId: $model->avatarFileId,
                    phone: $model->phone,
                );

                $oldFileIds = $user->getAllFileIds();
                $newFileIds = $profile->getAllFileIds();
                $toAdd = array_values(array_diff($newFileIds, $oldFileIds));
                $toRemove = array_values(array_diff($oldFileIds, $newFileIds));

                $filesById = [];

                if ($toAdd !== [] || $toRemove !== []) {
                    $filesById = $this->fileRepository->lockForUpdateByIds(
                        array_values(array_unique([...$toAdd, ...$toRemove])),
                    );
                }

                /** @var array<string, FileModel> $filesToPromote */
                $filesToPromote = [];

                foreach ($toAdd as $fileId) {
                    $file = $filesById[$fileId] ?? throw FileNotFoundException::forPayload($fileId);
                    $this->attachFilePolicy->assertCanAttach($file, $userId);
                    $filesToPromote[$fileId] = $file;
                }

                /** @var array<string, FileModel> $filesToDelete */
                $filesToDelete = [];

                foreach ($toRemove as $fileId) {
                    $file = $filesById[$fileId] ?? null;

                    if ($file === null) {
                        continue;
                    }

                    if ($this->fileRepository->isReferenced($fileId, excludeUserId: $userId)) {
                        continue;
                    }

                    $filesToDelete[$fileId] = $file;
                }

                // --- mutations ---
                $updated = $this->userRepository->save($profile);

                if ($model->password !== null) {
                    $this->refreshTokenService->revokeAllForUser($userId);
                }

                foreach ($filesToPromote as $file) {
                    if ($file->isTemporary()) {
                        $this->fileRepository->save($file->promotedToPermanent());
                    }
                }

                foreach ($filesToDelete as $file) {
                    $this->fileRepository->delete($file);
                    $this->outboxRepository->addStoragePurge($file->storageKey);
                }

                $this->userLifecycleService->afterUserPersisted($updated, created: false);

                return $updated;
            },
        );

        return UserViewModelMapper::fromModel($updatedUser, $this->fileDownloadUrlProvider);
    }
}
