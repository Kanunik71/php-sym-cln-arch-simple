<?php

declare(strict_types=1);

namespace App\Application\UseCase\File\Action;

use App\Application\Model\File\FileModel;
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
        $cursor = BatchUtils::FIRST_CURSOR;

        while (true) {
            /** @var string|null $nextCursor */
            $nextCursor = $this->transactionManager->run(function () use ($userId, $cursor): ?string {
                $files = $this->fileRepository->listByOwnerIdBatch($userId, $cursor, $this->batchSize);

                if ($files === []) {
                    return null;
                }

                $fileIds = array_map(static fn (FileModel $file): string => $file->id, $files);
                $lastId = $fileIds[count($fileIds) - 1];

                $this->fileLifecycleService->deleteBatch($fileIds);

                return $lastId;
            });

            if ($nextCursor === null) {
                return;
            }

            $cursor = $nextCursor;
            JitterUtils::pause($this->batchJitterMs);
        }
    }
}
