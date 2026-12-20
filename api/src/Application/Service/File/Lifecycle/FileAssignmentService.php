<?php

declare(strict_types=1);

namespace App\Application\Service\File\Lifecycle;

use App\Application\Event\File\FileReleasedEvent;
use App\Application\Exception\File\FileNotFoundException;
use App\Application\Model\File\FileChangesModel;
use App\Application\Policy\File\AttachFilePolicy;
use App\Application\Port\File\FileRepositoryInterface;
use App\Application\Port\Outbox\OutboxRepositoryInterface;

/**
 * Single entry point for file assignments of any aggregate:
 *
 * - diff() computes what is added/removed between the stored and the new set;
 * - assertAttachable() validates the new file ids (outside the transaction);
 * - apply() locks referenced files FOR KEY SHARE, re-checks their existence,
 *   promotes new files and queues FileReleasedEvent for removed ones inside the
 *   transaction. Deletion of orphaned files is done asynchronously by
 *   FileDeleteUnreferencedUseCase.
 */
final readonly class FileAssignmentService
{
    public function __construct(
        private AttachFilePolicy $attachFilePolicy,
        private FileRepositoryInterface $fileRepository,
        private FileLifecycleService $fileLifecycleService,
        private OutboxRepositoryInterface $outbox,
    ) {
    }

    /**
     * @param list<string> $oldFileIds
     * @param list<string> $newFileIds
     */
    public function diff(array $oldFileIds, array $newFileIds): FileChangesModel
    {
        $oldFileIds = array_values(array_unique($oldFileIds));
        $newFileIds = array_values(array_unique($newFileIds));

        return new FileChangesModel(
            newFileIds: $newFileIds,
            addedFileIds: array_values(array_diff($newFileIds, $oldFileIds)),
            removedFileIds: array_values(array_diff($oldFileIds, $newFileIds)),
        );
    }

    /**
     * @param list<string> $oldFileIds
     * @param list<string> $newFileIds
     */
    public function prepare(array $oldFileIds, array $newFileIds, string $userId): FileChangesModel
    {
        $changes = $this->diff($oldFileIds, $newFileIds);
        $this->assertAttachable($changes->newFileIds, $userId);

        return $changes;
    }

    /**
     * @param list<string> $fileIds
     */
    public function assertAttachable(array $fileIds, string $userId): void
    {
        if ($fileIds === []) {
            return;
        }

        $filesById = [];

        foreach ($this->fileRepository->listByIds($fileIds) as $file) {
            $filesById[$file->id] = $file;
        }

        $this->attachFilePolicy->assertCanAttachFiles($fileIds, $filesById, $userId);
    }

    /**
     * Must be called inside the transaction that writes the new file ids.
     */
    public function apply(FileChangesModel $changes): void
    {
        $this->lockAttachables($changes->newFileIds);
        $this->fileLifecycleService->promote($changes->newFileIds);

        foreach ($changes->removedFileIds as $fileId) {
            $this->outbox->addMessage(new FileReleasedEvent(fileId: $fileId));
        }
    }

    /**
     * Serializes attaching with release/cleanup of the same files: those delete
     * rows FOR UPDATE and purge objects, while the reference holds KEY SHARE
     * until the transaction commits.
     *
     * @param list<string> $fileIds
     */
    private function lockAttachables(array $fileIds): void
    {
        if ($fileIds === []) {
            return;
        }

        $lockedById = $this->fileRepository->lockForKeyShareByIds($fileIds);

        foreach ($fileIds as $fileId) {
            if (!isset($lockedById[$fileId])) {
                throw FileNotFoundException::forPayload($fileId);
            }
        }
    }
}
