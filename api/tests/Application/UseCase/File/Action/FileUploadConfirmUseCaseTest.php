<?php

declare(strict_types=1);

namespace App\Tests\Application\UseCase\File\Action;

use App\Application\Enum\File\FileStatusEnum;
use App\Application\Enum\File\FileUploadStatusEnum;
use App\Application\Exception\File\FileNotFoundException;
use App\Application\Exception\ValidationException;
use App\Application\Model\File\Action\FileUploadInitModel;
use App\Application\Model\File\FileModel;
use App\Application\Port\File\FileStorageInterface;
use App\Application\UseCase\File\Action\FileUploadConfirmUseCase;
use App\Application\UseCase\File\Action\FileUploadInitUseCase;
use App\Tests\DatabaseTestCase;
use App\Tests\Support\TestBed;

final class FileUploadConfirmUseCaseTest extends DatabaseTestCase
{
    public function testConfirmMovesObjectAndCreatesTemporaryFile(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $bytes = TestBed::minimalJpeg();
        $ticket = $this->bed->get(FileUploadInitUseCase::class)->execute(
            new FileUploadInitModel(
                originalName: 'photo.jpg',
                sizeBytes: strlen($bytes),
                mimeType: 'image/jpeg',
            ),
            userId: $user->getId(),
            accountId: $accountId,
        );
        $storage = $this->bed->get(FileStorageInterface::class);
        $storage->write($ticket->key, $bytes);

        $confirm = $this->bed->get(FileUploadConfirmUseCase::class);
        $view = $confirm->execute(
            uploadId: $ticket->uploadId,
            userId: $user->getId(),
            accountId: $accountId,
        );

        self::assertSame($ticket->uploadId, $view->id);
        self::assertSame(FileStatusEnum::Temporary, $view->status);
        self::assertSame('photo.jpg', $view->originalName);
        self::assertSame('image/jpeg', $view->mimeType);
        self::assertSame(strlen($bytes), $view->sizeBytes);

        $file = $this->bed->findFileById($ticket->uploadId);
        self::assertNotNull($file);
        self::assertSame($accountId, $file->accountId);

        self::assertFalse($storage->exists($ticket->key));
        self::assertTrue($storage->exists(FileModel::storageKey($ticket->uploadId)));
        self::assertSame(
            FileUploadStatusEnum::Completed,
            $this->bed->fileUploadRepository()->findById($ticket->uploadId)?->status,
        );

        $repeated = $confirm->execute(
            uploadId: $ticket->uploadId,
            userId: $user->getId(),
            accountId: $accountId,
        );
        self::assertSame($view->id, $repeated->id);
    }

    public function testConfirmFailsOnMimeMismatch(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $bytes = TestBed::minimalJpeg();
        $ticket = $this->bed->get(FileUploadInitUseCase::class)->execute(
            new FileUploadInitModel(
                originalName: 'photo.png',
                sizeBytes: strlen($bytes),
                mimeType: 'image/png',
            ),
            userId: $user->getId(),
            accountId: $accountId,
        );
        $this->bed->get(FileStorageInterface::class)->write($ticket->key, $bytes);

        try {
            $this->bed->get(FileUploadConfirmUseCase::class)->execute(
                uploadId: $ticket->uploadId,
                userId: $user->getId(),
                accountId: $accountId,
            );
            self::fail('Mime mismatch must fail confirmation.');
        } catch (ValidationException) {
            // expected
        }

        $upload = $this->bed->fileUploadRepository()->findById($ticket->uploadId);
        self::assertSame(FileUploadStatusEnum::Failed, $upload?->status);
        self::assertNull($this->bed->findFileById($ticket->uploadId));
    }

    public function testConfirmRejectsUploadFromAnotherAccount(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $otherAccountId = $this->bed->createAccountFor($user->getId(), 'Other account');
        $bytes = TestBed::minimalJpeg();
        $ticket = $this->bed->get(FileUploadInitUseCase::class)->execute(
            new FileUploadInitModel('photo.jpg', strlen($bytes), 'image/jpeg'),
            userId: $user->getId(),
            accountId: $accountId,
        );
        $this->bed->get(FileStorageInterface::class)->write($ticket->key, $bytes);

        try {
            $this->bed->get(FileUploadConfirmUseCase::class)->execute(
                uploadId: $ticket->uploadId,
                userId: $user->getId(),
                accountId: $otherAccountId,
            );
            self::fail('Upload session of another account must be hidden.');
        } catch (FileNotFoundException) {
            // expected
        }

        self::assertNull($this->bed->findFileById($ticket->uploadId));
        self::assertSame(
            FileUploadStatusEnum::Pending,
            $this->bed->fileUploadRepository()->findById($ticket->uploadId)?->status,
        );
    }
}
