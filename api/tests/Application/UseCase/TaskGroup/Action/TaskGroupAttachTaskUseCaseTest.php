<?php

declare(strict_types=1);

namespace App\Tests\Application\UseCase\TaskGroup\Action;

use App\Application\Event\TaskGroup\TaskGroupRecalculationByGroupIdsRequestedEvent;
use App\Application\Exception\Task\TaskNotFoundException;
use App\Application\Exception\TaskGroup\TaskGroupNotFoundException;
use App\Application\Exception\TaskGroup\UnauthorizedTaskGroupAccessException;
use App\Application\UseCase\TaskGroup\Action\TaskGroupAttachTaskUseCase;
use App\Shared\Utils\UidUtils;
use App\Tests\DatabaseTestCase;
use App\Tests\Support\Trait\Common\AssertMessengerTrait;

final class TaskGroupAttachTaskUseCaseTest extends DatabaseTestCase
{
    use AssertMessengerTrait;

    public function testAttachesTaskToTaskGroup(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $task = $this->bed->createTask($accountId, $user->getId(), 'Build feature');
        $otherTask = $this->bed->createTask($accountId, $user->getId(), 'Other feature');
        $group = $this->bed->createTaskGroupForTask($accountId, $otherTask->getId(), $user->getId(), 'Release 1.0');

        $attachTaskToTaskGroup = $this->bed->get(TaskGroupAttachTaskUseCase::class);

        $result = $attachTaskToTaskGroup->execute(
            userId: $user->getId(),
            taskId: $task->getId(),
            taskGroupId: $group->getId(),
            accountId: $accountId,
        );

        $this->assertSame($group->getId(), $result->id);
        $this->assertTrue(
            $this->bed->taskGroupTaskLink()->contains($group->getId(), $task->getId()),
        );

        $this->bed->relayOutbox();

        $this->assertDispatched(
            TaskGroupRecalculationByGroupIdsRequestedEvent::class,
            predicate: fn (TaskGroupRecalculationByGroupIdsRequestedEvent $event): bool => $event->accountId === $accountId
                && $event->taskGroupIds === [$group->getId()],
        );
    }

    public function testRejectsNonOwner(): void
    {
        $owner = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($owner->getId());
        $otherUser = $this->bed->createUser();
        $this->bed->addAccountMember($accountId, $otherUser->getId());
        $task = $this->bed->createTask($accountId, $owner->getId(), 'Build feature');
        $groupedTask = $this->bed->createTask($accountId, $owner->getId(), 'Other feature');
        $group = $this->bed->createTaskGroupForTask($accountId, $groupedTask->getId(), $owner->getId(), 'Release 1.0');

        $attachTaskToTaskGroup = $this->bed->get(TaskGroupAttachTaskUseCase::class);

        $this->expectException(UnauthorizedTaskGroupAccessException::class);

        $attachTaskToTaskGroup->execute(
            userId: $otherUser->getId(),
            taskId: $task->getId(),
            taskGroupId: $group->getId(),
            accountId: $accountId,
        );
    }

    public function testAttachIsIdempotent(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $task = $this->bed->createTask($accountId, $user->getId(), 'Build feature');
        $group = $this->bed->createTaskGroupForTask($accountId, $task->getId(), $user->getId(), 'Release 1.0');

        $attachTaskToTaskGroup = $this->bed->get(TaskGroupAttachTaskUseCase::class);

        $result = $attachTaskToTaskGroup->execute(
            userId: $user->getId(),
            taskId: $task->getId(),
            taskGroupId: $group->getId(),
            accountId: $accountId,
        );

        $this->assertSame($group->getId(), $result->id);
        $this->bed->relayOutbox();

        $this->assertDispatched(TaskGroupRecalculationByGroupIdsRequestedEvent::class, times: 0);
    }

    public function testThrowsWhenTaskGroupUnknown(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $task = $this->bed->createTask($accountId, $user->getId(), 'Build feature');

        $this->expectException(TaskGroupNotFoundException::class);

        $this->bed->get(TaskGroupAttachTaskUseCase::class)->execute(
            userId: $user->getId(),
            taskId: $task->getId(),
            taskGroupId: UidUtils::nil(),
            accountId: $accountId,
        );
    }

    public function testThrowsWhenTaskUnknown(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $task = $this->bed->createTask($accountId, $user->getId(), 'Build feature');
        $group = $this->bed->createTaskGroupForTask($accountId, $task->getId(), $user->getId(), 'Release 1.0');

        $this->expectException(TaskNotFoundException::class);

        $this->bed->get(TaskGroupAttachTaskUseCase::class)->execute(
            userId: $user->getId(),
            taskId: UidUtils::nil(),
            taskGroupId: $group->getId(),
            accountId: $accountId,
        );
    }

    public function testThrowsWhenTaskBelongsToAnotherAccount(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $otherAccountId = $this->bed->createAccountFor($user->getId(), 'Other account');
        $task = $this->bed->createTask($accountId, $user->getId(), 'Build feature');
        $group = $this->bed->createTaskGroupForTask($accountId, $task->getId(), $user->getId(), 'Release 1.0');
        $foreignTask = $this->bed->createTask($otherAccountId, $user->getId(), 'Foreign feature');

        $this->expectException(TaskNotFoundException::class);

        $this->bed->get(TaskGroupAttachTaskUseCase::class)->execute(
            userId: $user->getId(),
            taskId: $foreignTask->getId(),
            taskGroupId: $group->getId(),
            accountId: $accountId,
        );
    }
}
