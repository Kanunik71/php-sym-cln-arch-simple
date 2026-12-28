<?php

declare(strict_types=1);

namespace App\Application\Service\File\Lifecycle;

use App\Application\Enum\File\FileUploadStatusEnum;
use App\Application\Enum\Outbox\OutboxTypeEnum;
use App\Application\Event\File\StoragePurgeEvent;
use App\Application\Model\File\FileModel;
use App\Application\Model\File\FileUploadCleanupItemModel;
use App\Application\Model\Outbox\OutboxMessageModel;
use App\Application\Port\File\FileUploadRepositoryInterface;
use App\Application\Port\Outbox\OutboxWriterInterface;
use DateTimeImmutable;

/**
 * Single place for storage cleanup effects: removes upload sessions and queues
 * storage.purge intents for their staging/final objects and for any other
 * storage keys returned by retention or file cleanup. Must be called inside
 * the current transaction.
 */
final readonly class StoragePurgeService
{
    public function __construct(
        private FileUploadRepositoryInterface $uploadRepository,
        private OutboxWriterInterface $outbox,
    ) {
    }

    public function deleteUploadsByAccountId(string $accountId): void
    {
        $this->queueUploadItems($this->uploadRepository->deleteByAccountId($accountId));
    }

    public function deleteUploadsByOwnerIdAndAccountId(string $ownerId, string $accountId): void
    {
        $this->queueUploadItems($this->uploadRepository->deleteByOwnerIdAndAccount($ownerId, $accountId));
    }

    public function deleteUploadsByOwnerId(string $ownerId): void
    {
        $this->queueUploadItems($this->uploadRepository->deleteByOwnerId($ownerId));
    }

    public function deleteExpiredUploads(
        DateTimeImmutable $now,
        DateTimeImmutable $staleBefore,
        DateTimeImmutable $completedBefore,
        int $batchSize,
    ): int {
        $items = $this->uploadRepository->deleteExpiredBatch(
            $now,
            $staleBefore,
            $completedBefore,
            $batchSize,
        );
        $this->queueUploadItems($items);

        return count($items);
    }

    /**
     * @param list<string> $storageKeys
     */
    public function queueStoragePurge(array $storageKeys): void
    {
        if ($storageKeys === []) {
            return;
        }

        $this->outbox->addMessages(array_map(
            static fn (string $storageKey): OutboxMessageModel => new OutboxMessageModel(
                OutboxTypeEnum::StoragePurge,
                new StoragePurgeEvent(storageKey: $storageKey),
            ),
            $storageKeys,
        ));
    }

    /**
     * @param list<FileUploadCleanupItemModel> $items
     */
    private function queueUploadItems(array $items): void
    {
        $storageKeys = [];

        foreach ($items as $item) {
            if ($item->status === FileUploadStatusEnum::Completed) {
                continue;
            }

            $storageKeys[] = $item->stagingKey;
            $storageKeys[] = FileModel::storageKey($item->id);
        }

        $this->queueStoragePurge($storageKeys);
    }
}
