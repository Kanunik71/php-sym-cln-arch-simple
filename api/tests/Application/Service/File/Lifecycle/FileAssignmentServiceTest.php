<?php

declare(strict_types=1);

namespace App\Tests\Application\Service\File\Lifecycle;

use App\Application\Exception\File\FileNotFoundException;
use App\Application\Service\File\Lifecycle\FileAssignmentService;
use App\Shared\Utils\UidUtils;
use App\Tests\DatabaseTestCase;

final class FileAssignmentServiceTest extends DatabaseTestCase
{
    public function testDiffAndAssertRejectsMissingFile(): void
    {
        $user = $this->bed->seedDefaultUser();
        $assignment = $this->bed->get(FileAssignmentService::class);
        $missingFileId = UidUtils::generateString();

        $this->expectException(FileNotFoundException::class);

        $assignment->diffAndAssert([], [$missingFileId], $user->getId());
    }
}
