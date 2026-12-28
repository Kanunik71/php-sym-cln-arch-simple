<?php

declare(strict_types=1);

namespace App\Application\UseCase\File\Action;

use App\Application\Enum\File\FileUploadStatusEnum;
use App\Application\Exception\File\FileNotFoundException;
use App\Application\Exception\File\UnauthorizedFileAccessException;
use App\Application\Exception\ValidationException;
use App\Application\Mapper\File\FileViewModelMapper;
use App\Application\Model\File\FileModel;
use App\Application\Model\File\FileUploadModel;
use App\Application\Model\File\Read\FileViewModel;
use App\Application\Policy\File\UploadFilePolicy;
use App\Application\Port\File\FileRepositoryInterface;
use App\Application\Port\File\FileStorageInterface;
use App\Application\Port\File\FileUploadLockInterface;
use App\Application\Port\File\FileUploadRepositoryInterface;
use App\Application\Port\TransactionManagerInterface;
use App\Shared\Utils\DateUtils;
use DateTimeImmutable;

/**
 * Confirms an uploaded staging object: verifies its facts, moves it from
 * tmp/{id} to files/{id}, creates the Temporary account-scoped file row and marks
 * the upload session Completed (idempotent repeated calls return the same file).
 */
final readonly class FileUploadConfirmUseCase
{
    public function __construct(
        private FileUploadRepositoryInterface $uploadRepository,
        private FileUploadLockInterface $uploadLock,
        private FileRepositoryInterface $fileRepository,
        private FileStorageInterface $fileStorage,
        private UploadFilePolicy $uploadFilePolicy,
        private TransactionManagerInterface $transactionManager,
        private int $confirmingStaleSeconds = 300,
    ) {
    }

    public function execute(string $uploadId, string $userId, string $accountId): FileViewModel
    {
        $now = new DateTimeImmutable();

        /** @var FileUploadModel|FileViewModel|null $claimed */
        $claimed = $this->transactionManager->run(
            fn (): FileUploadModel|FileViewModel|null => $this->claim($uploadId, $userId, $accountId, $now),
        );

        if ($claimed instanceof FileViewModel) {
            return $claimed;
        }

        if ($claimed === null) {
            $file = $this->fileRepository->findById($uploadId);
            if ($file !== null && $file->ownerId === $userId && $file->accountId === $accountId) {
                return FileViewModelMapper::fromModel($file);
            }

            throw FileNotFoundException::forResource($uploadId);
        }

        try {
            $this->verifyAndMove($claimed);
            $file = $this->complete($claimed, $userId, $accountId);
        } catch (ValidationException $exception) {
            $this->markFailed($claimed->id);

            throw $exception;
        }

        return FileViewModelMapper::fromModel($file);
    }

    private function claim(
        string $uploadId,
        string $userId,
        string $accountId,
        DateTimeImmutable $now,
    ): FileUploadModel|FileViewModel|null {
        $upload = $this->uploadLock->lockForUpdateByIds([$uploadId])[$uploadId] ?? null;
        if ($upload === null) {
            return null;
        }

        if ($upload->accountId !== $accountId) {
            throw FileNotFoundException::forResource($uploadId);
        }

        if ($upload->ownerId !== $userId) {
            throw UnauthorizedFileAccessException::forUser($uploadId, $userId);
        }

        if ($upload->status === FileUploadStatusEnum::Completed) {
            $file = $this->fileRepository->findById($uploadId);
            if ($file === null || $file->ownerId !== $userId || $file->accountId !== $accountId) {
                throw FileNotFoundException::forResource($uploadId);
            }

            return FileViewModelMapper::fromModel($file);
        }

        if ($upload->status === FileUploadStatusEnum::Failed) {
            throw new ValidationException('Upload session has failed.');
        }

        if ($upload->isExpired($now)) {
            throw new ValidationException('Upload session has expired.');
        }

        $staleBefore = DateUtils::subSeconds($now, $this->confirmingStaleSeconds);
        if ($upload->status === FileUploadStatusEnum::Confirming && $upload->updatedAt > $staleBefore) {
            throw new ValidationException('Upload confirmation is already in progress.');
        }

        return $this->uploadRepository->save($upload->withStatus(FileUploadStatusEnum::Confirming));
    }

    private function verifyAndMove(FileUploadModel $upload): void
    {
        $stat = $this->fileStorage->stat($upload->stagingKey);
        if ($stat === null) {
            throw new ValidationException('Uploaded file is missing.');
        }

        if ($stat->sizeBytes !== $upload->sizeBytes) {
            throw new ValidationException('Uploaded file size mismatch.');
        }

        if ($stat->mimeType !== null && strtolower($stat->mimeType) !== strtolower($upload->mimeType)) {
            throw new ValidationException('Uploaded file mime type mismatch.');
        }

        $uploadError = $this->uploadFilePolicy->validate($stat->mimeType ?? $upload->mimeType, $stat->sizeBytes);
        if ($uploadError !== null) {
            throw new ValidationException($uploadError);
        }

        $this->fileStorage->move($upload->stagingKey, FileModel::storageKey($upload->id));
    }

    private function complete(FileUploadModel $upload, string $userId, string $accountId): FileModel
    {
        return $this->transactionManager->run(function () use ($upload, $userId, $accountId): FileModel {
            $locked = $this->uploadLock->lockForUpdateByIds([$upload->id])[$upload->id]
                ?? throw new ValidationException('Upload session disappeared.');

            if ($locked->accountId !== $accountId) {
                throw FileNotFoundException::forResource($upload->id);
            }

            if ($locked->ownerId !== $userId) {
                throw UnauthorizedFileAccessException::forUser($upload->id, $userId);
            }

            if ($locked->status === FileUploadStatusEnum::Completed) {
                $file = $this->fileRepository->findById($upload->id);
                if ($file === null || $file->ownerId !== $userId || $file->accountId !== $accountId) {
                    throw FileNotFoundException::forResource($upload->id);
                }

                return $file;
            }

            if ($locked->status !== FileUploadStatusEnum::Confirming) {
                throw new ValidationException('Upload session is not ready for completion.');
            }

            $file = $this->fileRepository->save(FileModel::createTemporary(
                ownerId: $locked->ownerId,
                originalName: $locked->originalName,
                mimeType: $locked->mimeType,
                sizeBytes: $locked->sizeBytes,
                accountId: $locked->accountId,
                id: $locked->id,
            ));
            $this->uploadRepository->save($locked->withStatus(FileUploadStatusEnum::Completed));

            return $file;
        });
    }

    private function markFailed(string $uploadId): void
    {
        $this->transactionManager->run(function () use ($uploadId): void {
            $locked = $this->uploadLock->lockForUpdateByIds([$uploadId])[$uploadId] ?? null;

            if ($locked !== null && $locked->status === FileUploadStatusEnum::Confirming) {
                $this->uploadRepository->save($locked->withStatus(FileUploadStatusEnum::Failed));
            }
        });
    }
}
