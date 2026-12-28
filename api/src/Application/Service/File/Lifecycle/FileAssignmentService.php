<?php

declare(strict_types=1);

namespace App\Application\Service\File\Lifecycle;

use App\Application\Enum\Outbox\OutboxTypeEnum;
use App\Application\Event\File\FileDetachedEvent;
use App\Application\Exception\File\FileNotFoundException;
use App\Application\Exception\File\UnauthorizedFileAccessException;
use App\Application\Model\File\FileChangesModel;
use App\Application\Model\File\FileModel;
use App\Application\Model\Outbox\OutboxMessageModel;
use App\Application\Policy\File\AttachFilePolicy;
use App\Application\Port\Outbox\OutboxWriterInterface;
use App\Shared\Utils\ArrayUtils;

/**
 * Single entry point for file assignments of any aggregate:
 *
 * - diff() computes what is added/removed between the stored and the new set;
 * - assertLockedAttachable() validates already locked files (FOR UPDATE) inside the transaction;
 * - apply() promotes new files and queues FileDetachedEvent for removed ones
 *   inside the transaction;
 * - detach() queues FileDetachedEvent for every file of a deleted aggregate.
 *   Deletion of orphaned files is done asynchronously by
 *   FileDeleteUnreferencedUseCase.
 */
final readonly class FileAssignmentService
{
    public function __construct(
        private AttachFilePolicy $attachFilePolicy,
        private FileLifecycleService $fileLifecycleService,
        private OutboxWriterInterface $outbox,
    ) {
    }

    /**
     * @param list<string> $oldFileIds
     * @param list<string> $newFileIds
     */
    public function diff(array $oldFileIds, array $newFileIds): FileChangesModel
    {
        $oldFileIds = ArrayUtils::uniquePreservingOrder($oldFileIds);
        $newFileIds = ArrayUtils::uniquePreservingOrder($newFileIds);

        return new FileChangesModel(
            newFileIds: $newFileIds,
            addedFileIds: array_values(array_diff($newFileIds, $oldFileIds)),
            removedFileIds: array_values(array_diff($oldFileIds, $newFileIds)),
        );
    }

    /**
     * Validates locked files passed as facts (map keyed by file id). No I/O is performed.
     *
     * @param list<string>             $fileIds
     * @param array<string, FileModel> $lockedFilesById
     */
    public function assertLockedAttachable(
        array $fileIds,
        array $lockedFilesById,
        string $userId,
        string $accountId,
    ): void {
        if ($fileIds === []) {
            return;
        }

        $this->assertFilesAttachable($fileIds, $lockedFilesById, $userId, $accountId);
    }

    /**
     * Must be called inside the transaction that writes the new file ids.
     */
    public function apply(FileChangesModel $changes): void
    {
        $this->fileLifecycleService->promote($changes->newFileIds);

        $this->detach($changes->removedFileIds);
    }

    /**
     * Queues one FileDetachedEvent per unique file id; called inside the transaction
     * when the files are no longer assigned to the aggregate (removed from the
     * set or the aggregate is deleted). Duplicate ids are dropped.
     *
     * @param list<string> $fileIds
     */
    public function detach(array $fileIds): void
    {
        $fileIds = ArrayUtils::uniquePreservingOrder($fileIds);

        if ($fileIds === []) {
            return;
        }

        $this->outbox->addMessages(array_map(
            static fn (string $fileId): OutboxMessageModel => new OutboxMessageModel(
                OutboxTypeEnum::FileDetached,
                new FileDetachedEvent(fileId: $fileId),
            ),
            $fileIds,
        ));
    }

    /**
     * @param list<string>             $fileIds
     * @param array<string, FileModel> $filesById
     */
    private function assertFilesAttachable(
        array $fileIds,
        array $filesById,
        string $userId,
        string $accountId,
    ): void {
        foreach ($fileIds as $fileId) {
            $file = $filesById[$fileId] ?? null;

            if ($file === null || $file->accountId !== $accountId) {
                throw FileNotFoundException::forPayload($fileId);
            }

            if (!$this->attachFilePolicy->canAttach($file, $userId)) {
                throw UnauthorizedFileAccessException::forPayload($file->id, $userId);
            }
        }
    }
}
