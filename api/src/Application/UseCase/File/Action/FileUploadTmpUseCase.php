<?php

declare(strict_types=1);

namespace App\Application\UseCase\File\Action;

use App\Application\Mapper\File\FileViewModelMapper;
use App\Application\Model\File\FileModel;
use App\Application\Model\File\Read\FileViewModel;
use App\Application\Policy\File\UploadFilePolicy;
use App\Application\Port\File\FileRepositoryInterface;
use App\Application\Port\File\FileStorageInterface;
use App\Application\Port\TransactionManagerInterface;
use Throwable;

final readonly class FileUploadTmpUseCase
{
    public function __construct(
        private UploadFilePolicy $uploadFilePolicy,
        private FileRepositoryInterface $fileRepository,
        private FileStorageInterface $fileStorage,
        private TransactionManagerInterface $transactionManager,
    ) {
    }

    /** @param resource|string $contents */
    public function execute(
        string $userId,
        string $originalName,
        string $mimeType,
        int $sizeBytes,
        mixed $contents,
    ): FileViewModel {
        $this->uploadFilePolicy->assertValidUpload($mimeType, $sizeBytes);

        $file = FileModel::createTemporary(
            ownerId: $userId,
            originalName: $originalName,
            mimeType: $mimeType,
            sizeBytes: $sizeBytes,
        );

        // Object first, then metadata: a failed write leaves no DB row, a failed
        // insert leaves at most an orphan object.
        $this->fileStorage->write($file->storageKey, $contents);

        try {
            $file = $this->transactionManager->run(
                fn (): FileModel => $this->fileRepository->save($file),
            );
        } catch (Throwable $exception) {
            try {
                $this->fileStorage->delete($file->storageKey);
            } catch (Throwable) {
                // Orphan object is harmless; cleanup removes unreferenced keys.
            }

            throw $exception;
        }

        return FileViewModelMapper::fromModel($file);
    }
}
