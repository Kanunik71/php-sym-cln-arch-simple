<?php

declare(strict_types=1);

namespace App\Tests\Application\UseCase\TaskGroup\Query;

use App\Application\UseCase\TaskGroup\Query\TaskGroupListQueryUseCase;
use App\Tests\DatabaseTestCase;
use App\Tests\Support\Trait\Model\AssertsTaskGroupModelTrait;

final class TaskGroupListQueryUseCaseTest extends DatabaseTestCase
{
    use AssertsTaskGroupModelTrait;

    public function testReturnsMappedTaskGroups(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $task = $this->bed->createTask($accountId, $user->getId(), 'Build feature');
        $group = $this->bed->createTaskGroupForTask($accountId, $task->getId(), $user->getId(), 'Release 1.0');

        $listTaskGroups = $this->bed->get(TaskGroupListQueryUseCase::class);

        $groups = $listTaskGroups->execute(
            userId: $user->getId(),
            taskId: $task->getId(),
            accountId: $accountId,
        );

        $this->assertCount(1, $groups);
        $this->assertSame('Release 1.0', $groups[0]->name);
        $this->assertTaskGroupModelMatches($group, $groups[0]);
    }
}
