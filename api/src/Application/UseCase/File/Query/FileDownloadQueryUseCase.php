<?php

declare(strict_types=1);

namespace App\Application\UseCase\File\Query;

use App\Application\Exception\File\FileNotFoundException;
use App\Application\Exception\File\UnauthorizedFileAccessException;
use App\Application\Model\File\Read\DownloadFileModel;
use App\Application\Port\File\FileDownloadSignatureVerifierInterface;
use App\Application\Port\File\FileRepositoryInterface;
use App\Application\Port\File\FileStorageInterface;

final readonly class FileDownloadQueryUseCase
{
    public function __construct(
        private FileDownloadSignatureVerifierInterface $signatureVerifier,
        private FileRepositoryInterface $fileRepository,
        private FileStorageInterface $fileStorage,
    ) {
    }

    public function execute(string $fileId, ?string $expiresAt, ?string $signature): DownloadFileModel
    {
        if (!$this->signatureVerifier->matches($fileId, $expiresAt, $signature)) {
            throw UnauthorizedFileAccessException::invalidSignature($fileId);
        }

        // Global active-file lookup by id: soft-deleted files are hidden, and account
        // liveness is intentionally not checked (accepted lag until retention purge).
        $file = $this->fileRepository->findById($fileId) ?? throw FileNotFoundException::forResource($fileId);

        if (!$this->fileStorage->exists($file->storageKey)) {
            throw FileNotFoundException::forResource($fileId);
        }

        return new DownloadFileModel(
            originalName: $file->originalName,
            mimeType: $file->mimeType,
            stream: $this->fileStorage->readStream($file->storageKey),
        );
    }
}
