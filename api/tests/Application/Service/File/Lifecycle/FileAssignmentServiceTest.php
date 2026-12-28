<?php

declare(strict_types=1);

namespace App\Tests\Application\Service\File\Lifecycle;

use App\Application\Exception\FailureRoleEnum;
use App\Application\Exception\File\FileNotFoundException;
use App\Application\Exception\File\UnauthorizedFileAccessException;
use App\Application\Model\File\FileModel;
use App\Application\Port\File\FileLockInterface;
use App\Application\Service\File\Lifecycle\FileAssignmentService;
use App\Shared\Utils\UidUtils;
use App\Tests\DatabaseTestCase;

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

    public function testDetachQueuesSingleEventPerUniqueFileId(): void
    {
        $assignment = $this->bed->get(FileAssignmentService::class);

        $this->bed->run(function () use ($assignment): void {
            $assignment->detach(['file-1', 'file-1', 'file-2']);
        });

        self::assertSame(2, $this->bed->outboxRowsCount());
    }

    public function testAssertLockedAttachableRejectsMissingFile(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $assignment = $this->bed->get(FileAssignmentService::class);
        $missingFileId = UidUtils::generateString();

        $this->expectException(FileNotFoundException::class);

        $assignment->assertLockedAttachable([$missingFileId], [], $user->getId(), $accountId);
    }

    public function testAssertLockedAttachableRejectsForeignFileAsPayloadError(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $otherUser = $this->bed->createUser(email: 'other@example.com');
        $this->bed->addAccountMember($accountId, $otherUser->getId());
        $foreignFile = $this->bed->uploadTmpImage($accountId, $otherUser->getId());
        $assignment = $this->bed->get(FileAssignmentService::class);

        try {
            $assignment->assertLockedAttachable(
                [$foreignFile->id],
                [$foreignFile->id => $foreignFile],
                $user->getId(),
                $accountId,
            );
            self::fail('Foreign file must be rejected.');
        } catch (UnauthorizedFileAccessException $exception) {
            self::assertSame(FailureRoleEnum::UnprocessablePayload, $exception->getRole());
        }
    }

    public function testAssertLockedAttachableRejectsFileFromAnotherAccountAsNotFound(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $otherAccountId = $this->bed->createAccountFor($user->getId(), 'Other account');
        $file = $this->bed->uploadTmpImage($otherAccountId, $user->getId());
        $assignment = $this->bed->get(FileAssignmentService::class);

        $this->expectException(FileNotFoundException::class);

        $assignment->assertLockedAttachable(
            [$file->id],
            [$file->id => $file],
            $user->getId(),
            $accountId,
        );
    }

    public function testAssertLockedAttachableRejectsGlobalFileAsNotFound(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $globalFile = $this->bed->uploadGlobalTmpImage($user->getId());
        $assignment = $this->bed->get(FileAssignmentService::class);

        $this->expectException(FileNotFoundException::class);

        $assignment->assertLockedAttachable(
            [$globalFile->id],
            [$globalFile->id => $globalFile],
            $user->getId(),
            $accountId,
        );
    }

    public function testAssertLockedAttachableChecksAccountUnderLock(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $otherAccountId = $this->bed->createAccountFor($user->getId(), 'Other account');
        $file = $this->bed->uploadTmpImage($otherAccountId, $user->getId());
        $assignment = $this->bed->get(FileAssignmentService::class);

        $fileLock = $this->bed->get(FileLockInterface::class);
        /** @var array<string, FileModel> $locked */
        $locked = $this->bed->run(
            fn (): array => $fileLock->lockForUpdateByIds([$file->id]),
        );

        $this->expectException(FileNotFoundException::class);

        $assignment->assertLockedAttachable([$file->id], $locked, $user->getId(), $accountId);
    }

    public function testAssertLockedAttachableAcceptsOwnedAccountFile(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $file = $this->bed->uploadTmpImage($accountId, $user->getId());
        $assignment = $this->bed->get(FileAssignmentService::class);
        $fileLock = $this->bed->get(FileLockInterface::class);

        $locked = $this->bed->run(
            fn (): array => $fileLock->lockForUpdateByIds([$file->id]),
        );

        $assignment->assertLockedAttachable([$file->id], $locked, $user->getId(), $accountId);

        self::assertArrayHasKey($file->id, $locked);
    }
}
