<?php

declare(strict_types=1);

namespace App\Tests\Application\Service\File\Lifecycle;

use App\Application\Exception\FailureRoleEnum;
use App\Application\Exception\File\FileNotFoundException;
use App\Application\Exception\File\UnauthorizedFileAccessException;
use App\Application\Port\File\FileLinkInterface;
use App\Application\Service\File\Lifecycle\FileAssignmentService;
use App\Shared\Utils\UidUtils;
use App\Tests\DatabaseTestCase;
use LogicException;

final class FileAssignmentServiceTest extends DatabaseTestCase
{
    public function testDiffDropsDuplicateFileIdsKeepingOrder(): void
    {
        $assignment = $this->bed->get(FileAssignmentService::class);

        $changes = $assignment->diff(['b', 'a', 'b'], ['c', 'b', 'c']);

        self::assertSame(['c', 'b'], $changes->newFileIds);
        self::assertSame(['c'], $changes->addedFileIds);
        self::assertSame(['a'], $changes->removedFileIds);
    }

    public function testPrepareChecksOwnerOnlyForAddedFiles(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $otherUser = $this->bed->createUser(email: 'other@example.com');
        $this->bed->addAccountMember($accountId, $otherUser->getId());
        $foreignFile = $this->bed->uploadTmpImage($accountId, $otherUser->getId());
        $ownFile = $this->bed->uploadTmpImage($accountId, $user->getId());
        $assignment = $this->bed->get(FileAssignmentService::class);

        $changes = $assignment->prepare(
            [$foreignFile->id],
            [$foreignFile->id, $ownFile->id],
            $user->getId(),
        );

        self::assertSame([$foreignFile->id, $ownFile->id], $changes->newFileIds);
        self::assertSame([$ownFile->id], $changes->addedFileIds);
        self::assertSame([], $changes->removedFileIds);
    }

    public function testPrepareRejectsAddedForeignFile(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $otherUser = $this->bed->createUser(email: 'other@example.com');
        $this->bed->addAccountMember($accountId, $otherUser->getId());
        $foreignFile = $this->bed->uploadTmpImage($accountId, $otherUser->getId());
        $assignment = $this->bed->get(FileAssignmentService::class);

        $this->expectException(UnauthorizedFileAccessException::class);

        $assignment->prepare([], [$foreignFile->id], $user->getId());
    }

    public function testDetachQueuesSingleEventPerUniqueFileId(): void
    {
        $assignment = $this->bed->get(FileAssignmentService::class);

        $this->bed->run(function () use ($assignment): void {
            $assignment->detach(['file-1', 'file-1', 'file-2']);
        });

        self::assertSame(2, $this->bed->outboxRowsCount());
    }

    public function testApplyReplacesLinkAndQueuesEventsForRemovedFileIds(): void
    {
        $assignment = $this->bed->get(FileAssignmentService::class);
        $link = new class implements FileLinkInterface {
            public function replaceFiles(string $entityId, array $fileIds): array
            {
                if ($entityId !== 'entity-1' || $fileIds !== ['file-3']) {
                    throw new LogicException('Unexpected replaceFiles() arguments.');
                }

                return ['file-1', 'file-2', 'file-1'];
            }

            public function deleteByEntityIds(array $entityIds): array
            {
                throw new LogicException('deleteByEntityIds() must not be called.');
            }
        };

        $this->bed->run(function () use ($assignment, $link): void {
            $assignment->apply($link, 'entity-1', ['file-3']);
        });

        self::assertSame(2, $this->bed->outboxRowsCount());
    }

    public function testApplyDeleteRemovesLinkAndQueuesEventsForRemovedFileIds(): void
    {
        $assignment = $this->bed->get(FileAssignmentService::class);
        $link = new class implements FileLinkInterface {
            public function replaceFiles(string $entityId, array $fileIds): array
            {
                throw new LogicException('replaceFiles() must not be called.');
            }

            public function deleteByEntityIds(array $entityIds): array
            {
                if ($entityIds !== ['entity-1', 'entity-2']) {
                    throw new LogicException('Unexpected deleteByEntityIds() arguments.');
                }

                return ['file-1', 'file-2'];
            }
        };

        $this->bed->run(function () use ($assignment, $link): void {
            $assignment->applyDelete($link, ['entity-1', 'entity-2']);
        });

        self::assertSame(2, $this->bed->outboxRowsCount());
    }

    public function testAssertAttachableRejectsMissingFile(): void
    {
        $user = $this->bed->seedDefaultUser();
        $assignment = $this->bed->get(FileAssignmentService::class);
        $missingFileId = UidUtils::generateString();

        $this->expectException(FileNotFoundException::class);

        $assignment->assertAttachable([$missingFileId], [], $user->getId());
    }

    public function testAssertAttachableRejectsForeignFileAsPayloadError(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $otherUser = $this->bed->createUser(email: 'other@example.com');
        $this->bed->addAccountMember($accountId, $otherUser->getId());
        $foreignFile = $this->bed->uploadTmpImage($accountId, $otherUser->getId());
        $assignment = $this->bed->get(FileAssignmentService::class);

        try {
            $assignment->assertAttachable(
                [$foreignFile->id],
                [$foreignFile],
                $user->getId(),
            );
            self::fail('Foreign file must be rejected.');
        } catch (UnauthorizedFileAccessException $exception) {
            self::assertSame(FailureRoleEnum::UnprocessablePayload, $exception->getRole());
        }
    }

    public function testAssertAttachableAcceptsOwnedFile(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $file = $this->bed->uploadTmpImage($accountId, $user->getId());
        $assignment = $this->bed->get(FileAssignmentService::class);
        $files = $this->bed->fileRepository()->listByIds([$file->id]);

        $assignment->assertAttachable([$file->id], $files, $user->getId());

        self::assertCount(1, $files);
    }
}
