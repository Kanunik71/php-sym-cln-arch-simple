<?php

declare(strict_types=1);

namespace App\Tests\Application\Policy\Task;

use App\Application\Enum\Task\TaskStatusEnum;
use App\Application\Exception\FailureRoleEnum;
use App\Application\Exception\Task\TaskNotFoundException;
use App\Application\Exception\Task\UnauthorizedTaskAccessException;
use App\Application\Model\Task\TaskModel;
use App\Application\Model\Task\TaskUserModel;
use App\Application\Policy\Task\TaskAccessPolicy;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class TaskAccessPolicyTest extends TestCase
{
    public function testOpenTaskIsAccessibleByAnyUser(): void
    {
        (new TaskAccessPolicy())->assertUserCanAccess([], 'user-1');

        $this->addToAssertionCount(1);
    }

    public function testAssignedUserIsAccessible(): void
    {
        (new TaskAccessPolicy())->assertUserCanAccess([TaskUserModel::create('user-1')], 'user-1');

        $this->addToAssertionCount(1);
    }

    public function testStrangerIsRejected(): void
    {
        $this->expectException(UnauthorizedTaskAccessException::class);

        (new TaskAccessPolicy())->assertUserCanAccess([TaskUserModel::create('user-1')], 'user-2');
    }

    public function testOwnerIsAccepted(): void
    {
        (new TaskAccessPolicy())->assertOwner('user-1', 'user-1');

        $this->addToAssertionCount(1);
    }

    public function testNonOwnerIsRejected(): void
    {
        $this->expectException(UnauthorizedTaskAccessException::class);

        (new TaskAccessPolicy())->assertOwner('user-1', 'user-2');
    }

    public function testAllowsAccessibleAndOpenTasks(): void
    {
        $assignedId = 'task-assigned';
        $openId = 'task-open';

        (new TaskAccessPolicy())->assertTasksAccessible(
            [$assignedId, $openId],
            [
                $assignedId => $this->task($assignedId),
                $openId => $this->task($openId),
            ],
            [
                $assignedId => [TaskUserModel::create('user-1')],
                $openId => [],
            ],
            null,
            'user-1',
        );

        $this->addToAssertionCount(1);
    }

    public function testThrowsWhenTaskIsNotAccessible(): void
    {
        $this->expectException(UnauthorizedTaskAccessException::class);

        (new TaskAccessPolicy())->assertTasksAccessible(
            ['task-1'],
            ['task-1' => $this->task('task-1')],
            ['task-1' => [TaskUserModel::create('user-1')]],
            null,
            'user-2',
        );
    }

    public function testMissingRouteTaskIsResourceError(): void
    {
        try {
            (new TaskAccessPolicy())->assertTasksAccessible(['missing'], [], [], 'missing', 'user-1');
            self::fail('Missing route task must throw.');
        } catch (TaskNotFoundException $exception) {
            self::assertSame(FailureRoleEnum::TargetResourceMissing, $exception->getRole());
        }
    }

    public function testMissingPayloadTaskIsPayloadError(): void
    {
        try {
            (new TaskAccessPolicy())->assertTasksAccessible(['missing'], [], [], null, 'user-1');
            self::fail('Missing payload task must throw.');
        } catch (TaskNotFoundException $exception) {
            self::assertSame(FailureRoleEnum::UnprocessablePayload, $exception->getRole());
        }
    }

    private function task(string $id): TaskModel
    {
        $now = new DateTimeImmutable();

        return new TaskModel(
            id: $id,
            ownerId: 'owner-1',
            name: 'Task',
            parentId: null,
            estimateTime: null,
            status: TaskStatusEnum::Initial,
            createdAt: $now,
            updatedAt: $now,
        );
    }
}
