<?php

declare(strict_types=1);

namespace App\Tests\Application\Policy\Task;

use App\Application\Model\Task\TaskUserModel;
use App\Application\Policy\Task\TaskAccessPolicy;
use PHPUnit\Framework\TestCase;

final class TaskAccessPolicyTest extends TestCase
{
    public function testOpenTaskIsAccessibleByAnyUser(): void
    {
        self::assertTrue((new TaskAccessPolicy())->canAccess([], 'user-1'));
    }

    public function testAssignedUserIsAccessible(): void
    {
        self::assertTrue((new TaskAccessPolicy())->canAccess([TaskUserModel::create('user-1')], 'user-1'));
    }

    public function testStrangerIsRejected(): void
    {
        self::assertFalse((new TaskAccessPolicy())->canAccess([TaskUserModel::create('user-1')], 'user-2'));
    }

    public function testOwnerIsAccepted(): void
    {
        self::assertTrue((new TaskAccessPolicy())->isOwner('user-1', 'user-1'));
    }

    public function testNonOwnerIsRejected(): void
    {
        self::assertFalse((new TaskAccessPolicy())->isOwner('user-1', 'user-2'));
    }

    public function testAllowsAccessibleAndOpenTasks(): void
    {
        $assignedId = 'task-assigned';
        $openId = 'task-open';

        self::assertTrue((new TaskAccessPolicy())->canAccessAll(
            [$assignedId, $openId],
            [
                $assignedId => [TaskUserModel::create('user-1')],
                $openId => [],
            ],
            'user-1',
        ));
    }

    public function testRejectsWhenAtLeastOneTaskIsNotAccessible(): void
    {
        self::assertFalse((new TaskAccessPolicy())->canAccessAll(
            ['task-1'],
            ['task-1' => [TaskUserModel::create('user-1')]],
            'user-2',
        ));
    }
}
