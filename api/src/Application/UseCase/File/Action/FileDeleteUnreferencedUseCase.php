<?php

declare(strict_types=1);

namespace App\Application\UseCase\File\Action;

use App\Application\Port\File\FileLockInterface;
use App\Application\Port\TransactionManagerInterface;
use App\Application\Service\File\Lifecycle\FileLifecycleService;

/**
 * Handles FileDetachedEvent: soft-deletes the file row when no aggregate
 * references it anymore (storage purge happens later during retention cleanup).
 * Looks the file up globally by id (a detached file may be a global avatar),
 * after the detaching transaction committed, so the reference check needs no exclusions.
 */
final readonly class FileDeleteUnreferencedUseCase
{
    public function __construct(
        private FileLockInterface $fileLock,
        private FileLifecycleService $fileLifecycleService,
        private TransactionManagerInterface $transactionManager,
    ) {
    }

    public function execute(string $fileId): void
    {
        $this->transactionManager->run(
            function () use ($fileId): void {
                $file = $this->fileLock->lockForUpdateByIds([$fileId])[$fileId] ?? null;

                if ($file === null) {
                    return;
                }

                $this->fileLifecycleService->deleteUnreferenced($file);
            },
        );
    }
}
