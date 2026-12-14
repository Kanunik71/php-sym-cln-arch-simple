<?php

declare(strict_types=1);

namespace App\Tests\Application\Policy\Task;

use App\Application\Exception\Task\UnauthorizedTaskAccessException;
use App\Application\Model\Task\TaskUserModel;
use App\Application\Policy\Task\TaskAccessPolicy;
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
}
