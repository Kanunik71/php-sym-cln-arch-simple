<?php

declare(strict_types=1);

namespace App\Application\UseCase\File\Action;

use App\Application\Enum\Outbox\OutboxTypeEnum;
use App\Application\Event\File\StoragePurgeEvent;
use App\Application\Model\Outbox\OutboxMessageModel;
use App\Application\Port\File\FileUploadRepositoryInterface;
use App\Application\Port\Outbox\OutboxWriterInterface;
use App\Application\Port\TransactionManagerInterface;
use App\Application\Service\File\Lifecycle\FileUploadPurgeKeyService;
use App\Application\Utils\Collection\BatchUtils;
use App\Shared\Utils\JitterUtils;

/**
 * Deletes upload sessions owned by the user in short batches and queues
 * storage purges for their staging/final keys (non-Completed sessions).
 */
final readonly class FileUploadDeleteOwnedByUserUseCase
{
    public function __construct(
        private FileUploadRepositoryInterface $uploadRepository,
        private OutboxWriterInterface $outbox,
        private FileUploadPurgeKeyService $purgeKeyService,
        private TransactionManagerInterface $transactionManager,
        private int $batchSize = 500,
        private int $batchJitterMs = 100,
    ) {
    }

    public function execute(string $ownerId): void
    {
        BatchUtils::drain(function () use ($ownerId): int {
            $deleted = $this->transactionManager->run(
                function () use ($ownerId): int {
                    $items = $this->uploadRepository->deleteByOwnerIdBatch($ownerId, $this->batchSize);
                    $storageKeys = $this->purgeKeyService->storageKeysFor($items);

                    if ($storageKeys !== []) {
                        $this->outbox->addMessages(array_map(
                            static fn (string $storageKey): OutboxMessageModel => new OutboxMessageModel(
                                OutboxTypeEnum::StoragePurge,
                                new StoragePurgeEvent(storageKey: $storageKey),
                            ),
                            $storageKeys,
                        ));
                    }

                    return count($items);
                },
            );

            if ($deleted > 0) {
                JitterUtils::pause($this->batchJitterMs);
            }

            return $deleted;
        });
    }
}
