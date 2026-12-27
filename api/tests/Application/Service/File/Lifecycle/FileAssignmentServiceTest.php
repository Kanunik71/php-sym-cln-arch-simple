<?php

declare(strict_types=1);

namespace App\Tests\Application\Service\File\Lifecycle;

use App\Application\Exception\FailureRoleEnum;
use App\Application\Exception\File\FileNotFoundException;
use App\Application\Exception\File\UnauthorizedFileAccessException;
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

    public function testDiffAndAssertRejectsMissingFile(): void
    {
        $user = $this->bed->seedDefaultUser();
        $assignment = $this->bed->get(FileAssignmentService::class);
        $missingFileId = UidUtils::generateString();

        $this->expectException(FileNotFoundException::class);

        $assignment->diffAndAssert([], [$missingFileId], $user->getId());
    }

    public function testDiffAndAssertRejectsForeignFileAsPayloadError(): void
    {
        $user = $this->bed->seedDefaultUser();
        $otherUser = $this->bed->createUser(email: 'other@example.com');
        $foreignFile = $this->bed->uploadTmpImage($otherUser->getId());
        $assignment = $this->bed->get(FileAssignmentService::class);

        try {
            $assignment->diffAndAssert([], [$foreignFile->id], $user->getId());
            self::fail('Foreign file must be rejected.');
        } catch (UnauthorizedFileAccessException $exception) {
            self::assertSame(FailureRoleEnum::UnprocessablePayload, $exception->getRole());
        }
    }
}
