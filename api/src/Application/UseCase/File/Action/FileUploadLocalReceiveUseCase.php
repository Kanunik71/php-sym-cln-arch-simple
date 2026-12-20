<?php

declare(strict_types=1);

namespace App\Application\UseCase\File\Action;

use App\Application\Enum\File\FileUploadStatusEnum;
use App\Application\Exception\File\FileNotFoundException;
use App\Application\Exception\File\UnauthorizedFileAccessException;
use App\Application\Exception\ValidationException;
use App\Application\Port\File\FileStorageInterface;
use App\Application\Port\File\FileUploadRepositoryInterface;
use App\Application\Port\File\FileUploadTicketProviderInterface;
use DateTimeImmutable;

/**
 * Local stand-in for a direct S3 presigned PUT: verifies the short-lived
 * signature and streams the request body into the staging object.
 */
final readonly class FileUploadLocalReceiveUseCase
{
    public function __construct(
        private FileUploadTicketProviderInterface $ticketProvider,
        private FileUploadRepositoryInterface $uploadRepository,
        private FileStorageInterface $fileStorage,
    ) {
    }

    /** @param resource|string $contents */
    public function execute(
        string $uploadId,
        ?string $expiresAt,
        ?string $signature,
        mixed $contents,
    ): void {
        if (!$this->ticketProvider->matches($uploadId, $expiresAt, $signature)) {
            throw UnauthorizedFileAccessException::invalidSignature($uploadId);
        }

        $upload = $this->uploadRepository->findById($uploadId)
            ?? throw FileNotFoundException::forResource($uploadId);

        if ($upload->status !== FileUploadStatusEnum::Pending) {
            throw new ValidationException('Upload session is not awaiting upload.');
        }

        if ($upload->isExpired(new DateTimeImmutable())) {
            throw new ValidationException('Upload session has expired.');
        }

        $this->fileStorage->write($upload->stagingKey, $contents);
    }
}
