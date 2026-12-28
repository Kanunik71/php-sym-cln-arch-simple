<?php

declare(strict_types=1);

namespace App\Tests\Application\Model\Task;

use App\Application\Enum\Task\TaskStatusEnum;
use App\Application\Enum\Task\TaskUserStatusEnum;
use App\Application\Exception\Task\InvalidTaskStatusTransitionException;
use App\Application\Exception\ValidationException;
use App\Application\Model\Task\TaskModel;
use App\Application\Model\Task\TaskUserModel;
use PHPUnit\Framework\TestCase;

final class TaskModelTest extends TestCase
{
    private const ACCOUNT_ID = '22222222-2222-2222-2222-222222222222';

    private const OWNER_ID = '11111111-1111-1111-1111-111111111111';

    public function testCreateSetsInitialStatus(): void
    {
        $task = TaskModel::create(self::ACCOUNT_ID, 'Parent task', self::OWNER_ID);
        $child = TaskModel::create(self::ACCOUNT_ID, 'Child task', self::OWNER_ID, parentId: $task->id);

        $this->assertSame(TaskStatusEnum::Initial, $task->status);
        $this->assertSame(self::ACCOUNT_ID, $task->accountId);
        $this->assertSame(self::OWNER_ID, $task->ownerId);
        $this->assertSame($task->id, $child->parentId);
    }

    public function testActivatedTransitionsStatus(): void
    {
        $task = TaskModel::create(self::ACCOUNT_ID, 'Draft task', self::OWNER_ID);
        $activated = $task->activated(estimateTime: 90);

        $this->assertSame(TaskStatusEnum::Active, $activated->status);
        $this->assertSame(90, $activated->estimateTime);
        $this->assertSame(self::OWNER_ID, $activated->ownerId);
        $this->assertSame(self::ACCOUNT_ID, $activated->accountId);
        $this->assertSame(TaskStatusEnum::Initial, $task->status);
    }

    public function testActivateRejectsInvalidTransition(): void
    {
        $task = TaskModel::create(self::ACCOUNT_ID, 'Draft task', self::OWNER_ID)->activated(30)->finished();

        $this->expectException(InvalidTaskStatusTransitionException::class);
        $task->activated(10);
    }

    public function testRejectsBlankName(): void
    {
        $this->expectException(ValidationException::class);
        TaskModel::create(self::ACCOUNT_ID, '   ', self::OWNER_ID);
    }

    public function testRejectsNameExceedingMaxLength(): void
    {
        $this->expectException(ValidationException::class);
        TaskModel::create(
            self::ACCOUNT_ID,
            str_repeat('a', TaskModel::NAME_MAX_LENGTH + 1),
            self::OWNER_ID,
        );
    }

    public function testRejectsNegativeEstimateTime(): void
    {
        $this->expectException(ValidationException::class);
        TaskModel::create(self::ACCOUNT_ID, 'Draft task', self::OWNER_ID, estimateTime: -1);
    }

    public function testTaskUserModelCreate(): void
    {
        $user = TaskUserModel::create('user-1', TaskUserStatusEnum::Active);
        $this->assertSame('user-1', $user->userId);
        $this->assertSame(TaskUserStatusEnum::Active, $user->status);
    }
}
