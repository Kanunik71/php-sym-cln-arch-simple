<?php

declare(strict_types=1);

namespace App\Application\Service\File\Lifecycle;

use App\Application\Enum\Outbox\OutboxTypeEnum;
use App\Application\Event\File\FileDetachedEvent;
use App\Application\Exception\File\FileNotFoundException;
use App\Application\Exception\File\UnauthorizedFileAccessException;
use App\Application\Model\File\FileChangesModel;
use App\Application\Model\Outbox\OutboxMessageModel;
use App\Application\Policy\File\AttachFilePolicy;
use App\Application\Port\File\FileRepositoryInterface;
use App\Application\Port\Outbox\OutboxWriterInterface;
use App\Application\Utils\Collection\ArrayUtils;

/**
 * Single entry point for file assignments of any aggregate:
 *
 * - diff() computes what is added/removed between the stored and the new set;
 * - assertAttachable() validates the new file ids (outside the transaction);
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
        private FileRepositoryInterface $fileRepository,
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
    public function diffAndAssert(array $oldFileIds, array $newFileIds, string $userId): FileChangesModel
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

        $filesById = ArrayUtils::keyById($this->fileRepository->listByIds($fileIds));

        foreach ($fileIds as $fileId) {
            $file = $filesById[$fileId] ?? throw FileNotFoundException::forPayload($fileId);
            if (!$this->attachFilePolicy->canAttach($file, $userId)) {
                throw UnauthorizedFileAccessException::forPayload($file->id, $userId);
            }
        }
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
     * Queues FileDetachedEvent for every file id; called inside the transaction
     * when the files are no longer assigned to the aggregate (removed from the
     * set or the aggregate is deleted).
     *
     * @param list<string> $fileIds unique file ids
     */
    public function detach(array $fileIds): void
    {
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
}
