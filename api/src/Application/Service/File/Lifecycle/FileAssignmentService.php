<?php

declare(strict_types=1);

namespace App\Application\Service\File\Lifecycle;

use App\Application\Event\File\FileReleasedEvent;
use App\Application\Exception\File\FileNotFoundException;
use App\Application\Model\File\FileChangesModel;
use App\Application\Model\File\FileModel;
use App\Application\Policy\File\AttachFilePolicy;
use App\Application\Port\File\FileRepositoryInterface;
use App\Application\Port\Outbox\OutboxRepositoryInterface;

/**
 * Single entry point for file assignments of any aggregate:
 *
 * - diff() computes what is added/removed between the stored and the new set;
 * - assertAttachable() validates the new file ids (outside the transaction);
 * - assertLocked() verifies the use case passed all newly referenced files
 *   locked FOR KEY SHARE;
 * - apply() promotes new files and queues FileReleasedEvent for removed ones
 *   inside the transaction. Deletion of orphaned files is done asynchronously
 *   by FileDeleteUnreferencedUseCase.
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
     * The use case owns the LOCK phase: newly referenced files must already be
     * locked FOR KEY SHARE and passed in. Must be called inside the transaction
     * that writes the new file ids, before the first mutation.
     *
     * @param array<string, FileModel> $lockedFilesById
     */
    public function assertLocked(FileChangesModel $changes, array $lockedFilesById): void
    {
        foreach ($changes->newFileIds as $fileId) {
            if (!isset($lockedFilesById[$fileId])) {
                throw FileNotFoundException::forPayload($fileId);
            }
        }
    }

    /**
     * Must be called inside the transaction that writes the new file ids.
     *
     * @param array<string, FileModel> $lockedFilesById
     */
    public function apply(FileChangesModel $changes, array $lockedFilesById): void
    {
        $this->assertLocked($changes, $lockedFilesById);

        $this->fileLifecycleService->promote($changes->newFileIds);

        foreach ($changes->removedFileIds as $fileId) {
            $this->outbox->addMessage(new FileReleasedEvent(fileId: $fileId));
        }
    }
}
