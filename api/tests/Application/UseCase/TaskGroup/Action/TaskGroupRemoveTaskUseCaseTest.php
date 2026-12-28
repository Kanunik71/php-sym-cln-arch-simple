<?php

declare(strict_types=1);

namespace App\Tests\Application\UseCase\TaskGroup\Action;

use App\Application\Event\TaskGroup\TaskGroupRecalculationByGroupIdsRequestedEvent;
use App\Application\Exception\TaskGroup\UnauthorizedTaskGroupAccessException;
use App\Application\UseCase\TaskGroup\Action\TaskGroupRemoveTaskUseCase;
use App\Tests\DatabaseTestCase;
use App\Tests\Support\Trait\Common\AssertMessengerTrait;

final class TaskGroupRemoveTaskUseCaseTest extends DatabaseTestCase
{
    use AssertMessengerTrait;

    public function testRemovesTaskFromTaskGroup(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $task = $this->bed->createTask($accountId, $user->getId(), 'Build feature');
        $group = $this->bed->createTaskGroupForTask($accountId, $task->getId(), $user->getId(), 'Release 1.0');

        $removeTaskFromTaskGroup = $this->bed->get(TaskGroupRemoveTaskUseCase::class);

        $result = $removeTaskFromTaskGroup->execute(
            userId: $user->getId(),
            taskId: $task->getId(),
            taskGroupId: $group->getId(),
            removeTaskId: $task->getId(),
            accountId: $accountId,
        );

        $this->assertSame($group->getId(), $result->id);
        $this->assertFalse(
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
        $group = $this->bed->createTaskGroupForTask($accountId, $task->getId(), $owner->getId(), 'Release 1.0');

        $removeTaskFromTaskGroup = $this->bed->get(TaskGroupRemoveTaskUseCase::class);

        $this->expectException(UnauthorizedTaskGroupAccessException::class);

        $removeTaskFromTaskGroup->execute(
            userId: $otherUser->getId(),
            taskId: $task->getId(),
            taskGroupId: $group->getId(),
            removeTaskId: $task->getId(),
            accountId: $accountId,
        );
    }
}
