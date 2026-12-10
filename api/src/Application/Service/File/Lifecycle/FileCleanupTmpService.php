<?php

declare(strict_types=1);

namespace App\Application\Service\File\Lifecycle;

use App\Application\Port\File\FileRepositoryInterface;
use App\Application\Port\File\FileStorageInterface;
use App\Application\Port\TransactionManagerInterface;
use DateInterval;
use DateTimeImmutable;

final readonly class FileCleanupTmpService
{
    public function __construct(
        private FileRepositoryInterface $fileRepository,
        private FileStorageInterface $fileStorage,
        private TransactionManagerInterface $transactionManager,
        private int $tmpTtlHours,
    ) {
    }

    public function execute(): int
    {
        $updatedBefore = (new DateTimeImmutable())->sub(new DateInterval(sprintf('PT%dH', $this->tmpTtlHours)));
        $expiredFiles = $this->fileRepository->listExpiredTemporary($updatedBefore);
        $deletedCount = 0;

        foreach ($expiredFiles as $file) {
            $this->transactionManager->run(
                function () use ($file): void {
                    $this->fileRepository->delete($file);
                },
            );
            $this->fileStorage->delete($file->storageKey);
            ++$deletedCount;
        }

        return $deletedCount;
    }
}
