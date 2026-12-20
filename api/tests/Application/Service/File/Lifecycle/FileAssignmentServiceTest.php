<?php

declare(strict_types=1);

namespace App\Tests\Application\Service\File\Lifecycle;

use App\Application\Exception\File\FileNotFoundException;
use App\Application\Service\File\Lifecycle\FileAssignmentService;
use App\Shared\Utils\UidUtils;
use App\Tests\DatabaseTestCase;

final class FileAssignmentServiceTest extends DatabaseTestCase
{
    public function testApplyRejectsFileMissingBeforeTransactionLock(): void
    {
        $assignment = $this->bed->get(FileAssignmentService::class);
        $missingFileId = UidUtils::generateString();

        $this->expectException(FileNotFoundException::class);

        $this->bed->run(function () use ($assignment, $missingFileId): void {
            $assignment->apply($assignment->diff([], [$missingFileId]));
        });
    }
}
