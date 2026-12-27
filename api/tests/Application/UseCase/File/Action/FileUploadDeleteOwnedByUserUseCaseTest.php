<?php

declare(strict_types=1);

namespace App\Tests\Application\UseCase\File\Action;

use App\Application\Model\File\Action\FileUploadInitModel;
use App\Application\Model\File\FileModel;
use App\Application\Port\File\FileStorageInterface;
use App\Application\Port\File\FileUploadRepositoryInterface;
use App\Application\Port\Outbox\OutboxWriterInterface;
use App\Application\Port\TransactionManagerInterface;
use App\Application\Service\File\Lifecycle\FileUploadPurgeKeyService;
use App\Application\UseCase\File\Action\FileUploadConfirmUseCase;
use App\Application\UseCase\File\Action\FileUploadDeleteOwnedByUserUseCase;
use App\Application\UseCase\File\Action\FileUploadInitUseCase;
use App\Tests\DatabaseTestCase;
use App\Tests\Support\TestBed;

final class FileUploadDeleteOwnedByUserUseCaseTest extends DatabaseTestCase
{
    public function testDeletesOwnedUploadSessionsInBatchesAndPurgesOnlyNonCompleted(): void
    {
        $owner = $this->bed->seedDefaultUser();
        $other = $this->bed->createUser(email: 'other-uploads@example.com');
        $bytes = TestBed::minimalJpeg();
        $storage = $this->bed->get(FileStorageInterface::class);
        $init = $this->bed->get(FileUploadInitUseCase::class);

        $pending = $init->execute(
            new FileUploadInitModel('pending.jpg', strlen($bytes), 'image/jpeg'),
            $owner->getId(),
        );
        $storage->write($pending->key, $bytes);
        $storage->write(FileModel::storageKey($pending->uploadId), $bytes);

        $completed = $init->execute(
            new FileUploadInitModel('completed.jpg', strlen($bytes), 'image/jpeg'),
            $owner->getId(),
        );
        $storage->write($completed->key, $bytes);
        $this->bed->get(FileUploadConfirmUseCase::class)->execute($completed->uploadId, $owner->getId());

        $foreign = $init->execute(
            new FileUploadInitModel('foreign.jpg', strlen($bytes), 'image/jpeg'),
            $other->getId(),
        );

        $cleanup = new FileUploadDeleteOwnedByUserUseCase(
            uploadRepository: $this->bed->get(FileUploadRepositoryInterface::class),
            outbox: $this->bed->get(OutboxWriterInterface::class),
            purgeKeyService: new FileUploadPurgeKeyService(),
            transactionManager: $this->bed->get(TransactionManagerInterface::class),
            batchSize: 1,
            batchJitterMs: 0,
        );
        $cleanup->execute($owner->getId());

        $uploads = $this->bed->get(FileUploadRepositoryInterface::class);
        self::assertNull($uploads->findById($pending->uploadId));
        self::assertNull($uploads->findById($completed->uploadId));
        self::assertNotNull($uploads->findById($foreign->uploadId));

        self::assertTrue($storage->exists($pending->key));
        self::assertTrue($storage->exists(FileModel::storageKey($pending->uploadId)));
        self::assertTrue($storage->exists(FileModel::storageKey($completed->uploadId)));

        $this->bed->relayOutbox();

        self::assertFalse($storage->exists($pending->key));
        self::assertFalse($storage->exists(FileModel::storageKey($pending->uploadId)));
        self::assertTrue($storage->exists(FileModel::storageKey($completed->uploadId)));
    }
}
