<?php

declare(strict_types=1);

namespace App\Tests\Application\UseCase\File\Action;

use App\Application\Model\File\Action\FileUploadInitModel;
use App\Application\Model\File\FileModel;
use App\Application\Port\File\FileStorageInterface;
use App\Application\Port\File\FileUploadRepositoryInterface;
use App\Application\UseCase\File\Action\FileCleanupUploadsUseCase;
use App\Application\UseCase\File\Action\FileUploadInitUseCase;
use App\Tests\DatabaseTestCase;
use App\Tests\Support\TestBed;

final class FileCleanupUploadsUseCaseTest extends DatabaseTestCase
{
    public function testDeletesExpiredSessionAndPurgesStagingObject(): void
    {
        $user = $this->bed->seedDefaultUser();
        $bytes = TestBed::minimalJpeg();
        $ticket = $this->bed->get(FileUploadInitUseCase::class)->execute(
            new FileUploadInitModel('photo.jpg', strlen($bytes), 'image/jpeg'),
            $user->getId(),
        );
        $storage = $this->bed->get(FileStorageInterface::class);
        $storage->write($ticket->key, $bytes);
        $this->bed->expireUpload($ticket->uploadId);

        $deleted = $this->bed->get(FileCleanupUploadsUseCase::class)->execute();

        self::assertSame(1, $deleted);
        self::assertNull($this->bed->get(FileUploadRepositoryInterface::class)->findById($ticket->uploadId));
        self::assertTrue($storage->exists($ticket->key));

        $this->bed->relayOutbox();

        self::assertFalse($storage->exists($ticket->key));
        self::assertFalse($storage->exists(FileModel::storageKey($ticket->uploadId)));
    }

    public function testKeepsActiveSession(): void
    {
        $user = $this->bed->seedDefaultUser();
        $bytes = TestBed::minimalJpeg();
        $ticket = $this->bed->get(FileUploadInitUseCase::class)->execute(
            new FileUploadInitModel('photo.jpg', strlen($bytes), 'image/jpeg'),
            $user->getId(),
        );

        $deleted = $this->bed->get(FileCleanupUploadsUseCase::class)->execute();

        self::assertSame(0, $deleted);
        self::assertNotNull($this->bed->get(FileUploadRepositoryInterface::class)->findById($ticket->uploadId));
        self::assertSame(0, $this->bed->outboxRowsCount());
    }
}
