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
use App\Application\Port\File\FileLinkInterface;
use App\Application\Port\File\FileRepositoryInterface;
use App\Application\Port\Outbox\OutboxWriterInterface;
use App\Application\Utils\Collection\CollectionUtils;
use App\Shared\Utils\ArrayUtils;

/**
 * Single entry point for file assignments of any aggregate:
 *
 * - diff() compares the stored and requested file id sets;
 * - prepare() diffs and validates that newly added files are attachable;
 * - assertAttachable() validates active files passed as facts;
 * - apply() replaces a file link set through a FileLinkInterface port and
 *   queues FileDetachedEvent for the file ids the link adapter detached;
 * - applyDelete() removes every file link of the entities and queues
 *   FileDetachedEvent for the detached file ids;
 * - detach() queues FileDetachedEvent for file ids removed outside a file link
 *   port (column-based avatar diff, known aggregate file ids, orphan batch).
 *   Deletion of orphaned files is done asynchronously by
 *   FileDeleteUnreferencedUseCase.
 */
final readonly class FileAssignmentService
{
    public function __construct(
        private AttachFilePolicy $attachFilePolicy,
        private FileRepositoryInterface $fileRepository,
        private OutboxWriterInterface $outbox,
    ) {
    }

    /**
     * @param list<string> $storedFileIds
     * @param list<string> $requestedFileIds
     */
    public function diff(array $storedFileIds, array $requestedFileIds): FileChangesModel
    {
        $storedFileIds = ArrayUtils::uniquePreservingOrder($storedFileIds);
        $requestedFileIds = ArrayUtils::uniquePreservingOrder($requestedFileIds);

        return new FileChangesModel(
            newFileIds: $requestedFileIds,
            addedFileIds: array_values(array_diff($requestedFileIds, $storedFileIds)),
            removedFileIds: array_values(array_diff($storedFileIds, $requestedFileIds)),
        );
    }

    /**
     * Diffs stored and requested file sets and validates only newly added files
     * (already attached files are not re-checked). Returns changes for the caller.
     *
     * @param list<string> $storedFileIds
     * @param list<string> $requestedFileIds
     */
    public function prepare(array $storedFileIds, array $requestedFileIds, string $userId): FileChangesModel
    {
        $changes = $this->diff($storedFileIds, $requestedFileIds);

        $this->assertAttachable(
            $changes->addedFileIds,
            $this->fileRepository->listByIds($changes->addedFileIds),
            $userId,
        );

        return $changes;
    }

    /**
     * Validates active files passed as facts. No I/O is performed.
     * $fileIds are the ids being attached, not the full aggregate file set;
     * already linked files must not be re-validated.
     *
     * @param list<string>    $fileIds
     * @param list<FileModel> $files
     */
    public function assertAttachable(
        array $fileIds,
        array $files,
        string $userId,
    ): void {
        $filesById = CollectionUtils::keyById($files);

        foreach ($fileIds as $fileId) {
            $file = $filesById[$fileId] ?? null;

            if ($file === null) {
                throw FileNotFoundException::forPayload($fileId);
            }

            if (!$this->attachFilePolicy->canAttach($file, $userId)) {
                throw UnauthorizedFileAccessException::forPayload($file->id, $userId);
            }
        }
    }

    /**
     * Replaces the aggregate's file link set through the link port and queues
     * FileDetachedEvent for every file id the replacement removed. Call it
     * inside the transaction closure (MUTATE phase) after the aggregate row
     * exists: the link adapter writes immediately and a retry re-reads the
     * current link set.
     *
     * @param list<string> $fileIds
     */
    public function apply(FileLinkInterface $link, string $entityId, array $fileIds): void
    {
        $this->detach($link->replaceFiles($entityId, $fileIds));
    }

    /**
     * Deletes every file link of the entities through the link port and queues
     * FileDetachedEvent for the detached file ids. Call it inside the
     * transaction closure (MUTATE phase) after the aggregate delete.
     *
     * @param list<string> $entityIds
     */
    public function applyDelete(FileLinkInterface $link, array $entityIds): void
    {
        $this->detach($link->deleteByEntityIds($entityIds));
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

        $this->outbox->addMessages(array_map(
            static fn (string $fileId): OutboxMessageModel => new OutboxMessageModel(
                OutboxTypeEnum::FileDetached,
                new FileDetachedEvent(fileId: $fileId),
            ),
            $fileIds,
        ));
    }
}
