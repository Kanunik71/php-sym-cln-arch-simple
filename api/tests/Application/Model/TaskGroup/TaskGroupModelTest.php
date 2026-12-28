<?php

declare(strict_types=1);

namespace App\Tests\Application\Model\TaskGroup;

use App\Application\Enum\TaskGroup\TaskGroupStatusEnum;
use App\Application\Exception\ValidationException;
use App\Application\Model\TaskGroup\TaskGroupModel;
use App\Shared\Utils\UidUtils;
use PHPUnit\Framework\TestCase;

final class TaskGroupModelTest extends TestCase
{
    public function testCreateDefaultsToInitial(): void
    {
        $group = TaskGroupModel::create(UidUtils::generateString(), 'Empty group', UidUtils::generateString());

        $this->assertSame(TaskGroupStatusEnum::Initial, $group->status);
    }

    public function testCreateKeepsAccountAndOwner(): void
    {
        $accountId = UidUtils::generateString();
        $ownerId = UidUtils::generateString();
        $group = TaskGroupModel::create($accountId, 'Owned group', $ownerId);

        $this->assertSame($accountId, $group->accountId);
        $this->assertSame($ownerId, $group->ownerId);
    }

    public function testRejectsNameExceedingMaxLength(): void
    {
        $this->expectException(ValidationException::class);
        TaskGroupModel::create(
            UidUtils::generateString(),
            str_repeat('a', TaskGroupModel::NAME_MAX_LENGTH + 1),
            UidUtils::generateString(),
        );
    }
}
