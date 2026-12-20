<?php

declare(strict_types=1);

namespace App\Application\UseCase\File\Action;

use App\Application\Port\File\FileRepositoryInterface;
use App\Application\Port\TransactionManagerInterface;
use App\Application\Service\File\Lifecycle\FileLifecycleService;

/**
 * Handles FileReleasedEvent: deletes the file row and queues its storage purge
 * when no aggregate references the file anymore. Runs after the releasing
 * transaction committed, so the reference check needs no exclusions.
 */
final readonly class FileDeleteUnreferencedUseCase
{
    public function __construct(
        private FileRepositoryInterface $fileRepository,
        private FileLifecycleService $fileLifecycleService,
        private TransactionManagerInterface $transactionManager,
    ) {
    }

    public function execute(string $fileId): void
    {
        $this->transactionManager->run(
            function () use ($fileId): void {
                $file = $this->fileRepository->lockForUpdateByIds([$fileId])[$fileId] ?? null;

                if ($file === null) {
                    return;
                }

                $this->fileLifecycleService->deleteUnreferenced($file);
            },
        );
    }
}
