<?php

declare(strict_types=1);

namespace App\Tests\Application\UseCase\File\Action;

use App\Application\Enum\File\FileStatusEnum;
use App\Application\Enum\File\FileUploadStatusEnum;
use App\Application\Exception\ValidationException;
use App\Application\Model\File\Action\FileUploadInitModel;
use App\Application\Model\File\FileModel;
use App\Application\Port\File\FileStorageInterface;
use App\Application\Port\File\FileUploadRepositoryInterface;
use App\Application\UseCase\File\Action\FileUploadConfirmUseCase;
use App\Application\UseCase\File\Action\FileUploadInitUseCase;
use App\Tests\DatabaseTestCase;
use App\Tests\Support\TestBed;

final class FileUploadConfirmUseCaseTest extends DatabaseTestCase
{
    public function testConfirmMovesObjectAndCreatesTemporaryFile(): void
    {
        $user = $this->bed->seedDefaultUser();
        $bytes = TestBed::minimalJpeg();
        $ticket = $this->bed->get(FileUploadInitUseCase::class)->execute(
            new FileUploadInitModel(
                originalName: 'photo.jpg',
                sizeBytes: strlen($bytes),
                mimeType: 'image/jpeg',
                checksumSha256: hash('sha256', $bytes),
            ),
            $user->getId(),
        );
        $storage = $this->bed->get(FileStorageInterface::class);
        $storage->write($ticket->key, $bytes);

        $confirm = $this->bed->get(FileUploadConfirmUseCase::class);
        $view = $confirm->execute($ticket->uploadId, $user->getId());

        self::assertSame($ticket->uploadId, $view->id);
        self::assertSame(FileStatusEnum::Temporary, $view->status);
        self::assertSame('photo.jpg', $view->originalName);
        self::assertSame('image/jpeg', $view->mimeType);
        self::assertSame(strlen($bytes), $view->sizeBytes);

        self::assertFalse($storage->exists($ticket->key));
        self::assertTrue($storage->exists(FileModel::storageKey($ticket->uploadId)));
        self::assertSame(
            FileUploadStatusEnum::Completed,
            $this->bed->get(FileUploadRepositoryInterface::class)->findById($ticket->uploadId)?->status,
        );

        $repeated = $confirm->execute($ticket->uploadId, $user->getId());
        self::assertSame($view->id, $repeated->id);
    }

    public function testConfirmFailsOnChecksumMismatch(): void
    {
        $user = $this->bed->seedDefaultUser();
        $bytes = TestBed::minimalJpeg();
        $ticket = $this->bed->get(FileUploadInitUseCase::class)->execute(
            new FileUploadInitModel(
                originalName: 'photo.jpg',
                sizeBytes: strlen($bytes),
                mimeType: 'image/jpeg',
                checksumSha256: hash('sha256', 'other bytes'),
            ),
            $user->getId(),
        );
        $this->bed->get(FileStorageInterface::class)->write($ticket->key, $bytes);

        try {
            $this->bed->get(FileUploadConfirmUseCase::class)->execute($ticket->uploadId, $user->getId());
            self::fail('Checksum mismatch must fail confirmation.');
        } catch (ValidationException) {
            // expected
        }

        $upload = $this->bed->get(FileUploadRepositoryInterface::class)->findById($ticket->uploadId);
        self::assertSame(FileUploadStatusEnum::Failed, $upload?->status);
        self::assertNull($this->bed->findFileById($ticket->uploadId));
    }
}
