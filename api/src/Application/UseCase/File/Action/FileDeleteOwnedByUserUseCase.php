<?php

declare(strict_types=1);

namespace App\Application\UseCase\File\Action;

use App\Application\Port\File\FileRepositoryInterface;
use App\Application\Port\TransactionManagerInterface;
use App\Application\Service\File\Lifecycle\FileLifecycleService;
use App\Application\Utils\Collection\BatchUtils;
use App\Shared\Utils\JitterUtils;

final readonly class FileDeleteOwnedByUserUseCase
{
    public function __construct(
        private FileRepositoryInterface $fileRepository,
        private FileLifecycleService $fileLifecycleService,
        private TransactionManagerInterface $transactionManager,
        private int $batchSize = 500,
        private int $batchJitterMs = 100,
    ) {
    }

    public function execute(string $userId): void
    {
        BatchUtils::stream(
            fetch: fn (string $cursor): array => $this->fileRepository->listOwnedIdsBatch(
                $userId,
                $cursor,
                $this->batchSize,
            ),
            cursorOf: static fn (array $batch): string => BatchUtils::last($batch),
            handle: function (array $batch): void {
                $this->transactionManager->run(function () use ($batch): void {
                    $this->fileLifecycleService->deleteBatch($batch);
                });
                JitterUtils::pause($this->batchJitterMs);
            },
        );
    }
}
