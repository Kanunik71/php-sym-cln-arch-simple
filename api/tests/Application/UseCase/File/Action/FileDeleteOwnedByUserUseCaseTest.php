<?php

declare(strict_types=1);

namespace App\Tests\Application\UseCase\File\Action;

use App\Application\Port\TransactionManagerInterface;
use App\Application\Service\File\Lifecycle\FileLifecycleService;
use App\Application\UseCase\File\Action\FileDeleteOwnedByUserUseCase;
use App\Tests\DatabaseTestCase;

final class FileDeleteOwnedByUserUseCaseTest extends DatabaseTestCase
{
    public function testDeletesOwnedFilesInBatchesAndKeepsForeignFiles(): void
    {
        $user = $this->bed->seedDefaultUser();
        $other = $this->bed->createUser();
        $first = $this->bed->uploadTmpImage($user->getId());
        $second = $this->bed->uploadTmpImage($user->getId());
        $foreign = $this->bed->uploadTmpImage($other->getId());

        $cleanup = new FileDeleteOwnedByUserUseCase(
            fileRepository: $this->bed->fileRepository(),
            fileLifecycleService: $this->bed->get(FileLifecycleService::class),
            transactionManager: $this->bed->get(TransactionManagerInterface::class),
            batchSize: 1,
            batchJitterMs: 0,
        );
        $cleanup->execute($user->getId());

        $this->bed->clear();
        self::assertNull($this->bed->findFileById($first->id));
        self::assertNull($this->bed->findFileById($second->id));
        self::assertNotNull($this->bed->findFileById($foreign->id));
    }
}
