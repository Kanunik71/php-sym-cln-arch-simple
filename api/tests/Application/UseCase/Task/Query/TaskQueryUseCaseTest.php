<?php

declare(strict_types=1);

namespace App\Tests\Application\UseCase\Task\Query;

use App\Application\Enum\Task\TaskUserStatusEnum;
use App\Application\Exception\Task\TaskNotFoundException;
use App\Application\Exception\Task\UnauthorizedTaskAccessException;
use App\Application\Model\Task\TaskUserModel;
use App\Application\UseCase\Task\Query\TaskQueryUseCase;
use App\Tests\DatabaseTestCase;
use App\Tests\Support\Trait\Model\AssertsTaskModelTrait;

final class TaskQueryUseCaseTest extends DatabaseTestCase
{
    use AssertsTaskModelTrait;

    public function testReturnsMappedTask(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $task = $this->bed->createTask($accountId, $user->getId(), 'Learn Symfony');

        $getTask = $this->bed->get(TaskQueryUseCase::class);

        $result = $getTask->execute(taskId: $task->getId(), userId: $user->getId(), accountId: $accountId);

        $this->assertSame($task->getId(), $result->id);
        $this->assertSame('Learn Symfony', $result->name);
        $this->assertTaskModelMatches($task, $result);
    }

    public function testThrowsWhenAccessingAnotherUsersTask(): void
    {
        $owner = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($owner->getId());
        $task = $this->bed->createActiveTask($accountId, $owner->getId(), 'Owner task');
        $other = $this->bed->createUser(email: 'other@example.com');
        $this->bed->addAccountMember($accountId, $other->getId());

        $getTask = $this->bed->get(TaskQueryUseCase::class);

        $this->expectException(UnauthorizedTaskAccessException::class);

        $getTask->execute(taskId: $task->getId(), userId: $other->getId(), accountId: $accountId);
    }

    public function testThrowsWhenAccessingTaskOfAnotherAccount(): void
    {
        $owner = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($owner->getId());
        $otherAccountId = $this->bed->createAccountFor($owner->getId(), 'Other account');
        $task = $this->bed->createTask($otherAccountId, $owner->getId(), 'Foreign');

        $this->expectException(TaskNotFoundException::class);

        $this->bed->get(TaskQueryUseCase::class)->execute(
            taskId: $task->getId(),
            userId: $owner->getId(),
            accountId: $accountId,
        );
    }

    public function testOwnerWithoutMembershipCannotRead(): void
    {
        $owner = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($owner->getId());
        $participant = $this->bed->createUser(email: 'participant@example.com');
        $this->bed->addAccountMember($accountId, $participant->getId());
        $task = $this->bed->createTask(
            $accountId,
            $owner->getId(),
            'Closed',
            users: [TaskUserModel::create($participant->getId(), TaskUserStatusEnum::Active)],
        );

        $result = $this->bed->get(TaskQueryUseCase::class)->execute(
            taskId: $task->getId(),
            userId: $participant->getId(),
            accountId: $accountId,
        );
        $this->assertSame($task->getId(), $result->id);

        $this->expectException(UnauthorizedTaskAccessException::class);

        $this->bed->get(TaskQueryUseCase::class)->execute(
            taskId: $task->getId(),
            userId: $owner->getId(),
            accountId: $accountId,
        );
    }
}
