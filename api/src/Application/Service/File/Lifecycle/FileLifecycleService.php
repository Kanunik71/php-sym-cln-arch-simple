<?php

declare(strict_types=1);

namespace App\Application\Service\File\Lifecycle;

use App\Application\Enum\Outbox\OutboxTypeEnum;
use App\Application\Event\File\StoragePurgeEvent;
use App\Application\Model\File\FileModel;
use App\Application\Model\Outbox\OutboxMessageModel;
use App\Application\Port\File\FileRepositoryInterface;
use App\Application\Port\Outbox\OutboxWriterInterface;
use DateTimeImmutable;

final readonly class FileLifecycleService
{
    public function __construct(
        private FileRepositoryInterface $fileRepository,
        private OutboxWriterInterface $outbox,
    ) {
    }

    /**
     * Promotes locked temporary files to permanent. Idempotent: files that are
     * already permanent (for example promoted by a concurrent request) are kept as is.
     *
     * @param list<string> $fileIds
     */
    public function promote(array $fileIds): void
    {
        $this->fileRepository->promoteToPermanentByIds($fileIds);
    }

    /**
     * Deletes a locked file row and queues the storage purge when no aggregate
     * still references the file.
     */
    public function deleteUnreferenced(FileModel $file): void
    {
        if ($this->fileRepository->isReferenced($file->id)) {
            return;
        }

        $this->fileRepository->delete($file);
        $this->outbox->addMessage(
            OutboxTypeEnum::StoragePurge,
            new StoragePurgeEvent(storageKey: $file->storageKey),
        );
    }

    /**
     * Deletes the file rows in one statement and queues their storage purges
     * in the outbox; must be called inside the transaction.
     *
     * @param list<string> $fileIds
     *
     * @return int number of deleted rows
     */
    public function deleteBatch(array $fileIds): int
    {
        if ($fileIds === []) {
            return 0;
        }

        $storageKeys = $this->fileRepository->deleteByIdsReturningStorageKeys($fileIds);
        $this->addStoragePurges($storageKeys);

        return count($storageKeys);
    }

    /**
     * Deletes one batch of expired Temporary files and records storage purges
     * in the outbox. Must be called inside the current transaction.
     */
    public function deleteExpiredTemporaryBatch(DateTimeImmutable $updatedBefore, int $limit): int
    {
        $storageKeys = $this->fileRepository->deleteExpiredTemporaryBatch($updatedBefore, $limit);

        if ($storageKeys !== []) {
            $this->addStoragePurges($storageKeys);
        }

        return count($storageKeys);
    }

    /**
     * @param list<string> $storageKeys
     */
    private function addStoragePurges(array $storageKeys): void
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
}
