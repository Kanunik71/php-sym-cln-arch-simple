<?php

declare(strict_types=1);

namespace App\Tests\Application\UseCase\TaskGroup\Query;

use App\Application\Enum\TaskGroup\TaskGroupStatusEnum;
use App\Application\UseCase\TaskGroup\Query\TaskGroupQueryUseCase;
use App\Tests\DatabaseTestCase;
use App\Tests\Support\Trait\Model\AssertsTaskGroupModelTrait;

final class TaskGroupQueryUseCaseTest extends DatabaseTestCase
{
    use AssertsTaskGroupModelTrait;

    public function testReturnsMappedTaskGroup(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $task = $this->bed->createFinishedTask($accountId, $user->getId(), 'Build feature', 60);
        $group = $this->bed->createTaskGroupForTask($accountId, $task->getId(), $user->getId(), 'Release 1.0');

        $getTaskGroup = $this->bed->get(TaskGroupQueryUseCase::class);

        $result = $getTaskGroup->execute(
            userId: $user->getId(),
            taskId: $task->getId(),
            taskGroupId: $group->getId(),
            accountId: $accountId,
        );

        $this->assertSame($group->getId(), $result->id);
        $this->assertSame('Release 1.0', $result->name);
        $this->assertSame(TaskGroupStatusEnum::Completed, $result->status);
        $this->assertTaskGroupModelMatches($group, $result);
    }
}
