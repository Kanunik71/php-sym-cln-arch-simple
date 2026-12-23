<?php

declare(strict_types=1);

namespace App\Tests\Application\UseCase\TaskGroup\Action;

use App\Application\Enum\Task\TaskUserStatusEnum;
use App\Application\Event\TaskGroup\TaskGroupRecalculationByGroupIdsRequestedEvent;
use App\Application\Exception\FailureRoleEnum;
use App\Application\Exception\Task\TaskNotFoundException;
use App\Application\Exception\Task\UnauthorizedTaskAccessException;
use App\Application\Model\Task\TaskUserModel;
use App\Application\Model\TaskGroup\Action\TaskGroupCreateModel;
use App\Application\UseCase\TaskGroup\Action\TaskGroupCreateUseCase;
use App\Shared\Utils\UidUtils;
use App\Tests\DatabaseTestCase;
use App\Tests\Support\Trait\Common\AssertMessengerTrait;

final class TaskGroupCreateUseCaseTest extends DatabaseTestCase
{
    use AssertMessengerTrait;

    public function testCreatesTaskGroupWithTaskIds(): void
    {
        $user = $this->bed->seedDefaultUser();
        $task = $this->bed->createTask(ownerId: $user->getId(), name: 'Build feature');
        $otherTask = $this->bed->createTask(ownerId: $user->getId(), name: 'Other feature');
        $create = new TaskGroupCreateModel(
            name: 'Release 1.0',
            taskIds: [$task->getId(), $otherTask->getId()],
        );

        $createTaskGroup = $this->bed->get(TaskGroupCreateUseCase::class);

        $result = $createTaskGroup->execute(
            $create,
            userId: $user->getId(),
        );

        $this->assertSame($create->name, $result->name);
        $this->assertSame($user->getId(), $result->ownerId);
        $this->assertTrue(
            $this->bed->taskGroupTaskLink()->contains($result->id, $task->getId()),
        );
        $this->assertTrue(
            $this->bed->taskGroupTaskLink()->contains($result->id, $otherTask->getId()),
        );

        $this->bed->relayOutbox();

        $this->assertDispatched(
            TaskGroupRecalculationByGroupIdsRequestedEvent::class,
            predicate: fn (TaskGroupRecalculationByGroupIdsRequestedEvent $event): bool => $event->taskGroupIds === [$result->id],
        );
    }

    public function testCreatesEmptyTaskGroupWithoutRecalculation(): void
    {
        $user = $this->bed->seedDefaultUser();
        $create = new TaskGroupCreateModel(name: 'Empty group');

        $createTaskGroup = $this->bed->get(TaskGroupCreateUseCase::class);

        $result = $createTaskGroup->execute(
            $create,
            userId: $user->getId(),
        );

        $this->assertSame($create->name, $result->name);
        $this->assertSame($user->getId(), $result->ownerId);
        $this->bed->relayOutbox();

        $this->assertDispatched(TaskGroupRecalculationByGroupIdsRequestedEvent::class, times: 0);
    }

    public function testThrowsWhenTaskUnknown(): void
    {
        $user = $this->bed->seedDefaultUser();

        $this->expectException(TaskNotFoundException::class);

        $this->bed->get(TaskGroupCreateUseCase::class)->execute(
            new TaskGroupCreateModel(name: 'Release 1.0', taskIds: [UidUtils::nil()]),
            userId: $user->getId(),
        );
    }

    public function testThrowsWhenTaskIsNotAccessible(): void
    {
        $owner = $this->bed->seedDefaultUser();
        $otherUser = $this->bed->createUser(email: 'other@example.com');
        // a task with participants — otherwise it is open to everyone
        $task = $this->bed->createTask(
            ownerId: $owner->getId(),
            name: 'Foreign task',
            users: [TaskUserModel::create($owner->getId(), TaskUserStatusEnum::Active)],
        );

        try {
            $this->bed->get(TaskGroupCreateUseCase::class)->execute(
                new TaskGroupCreateModel(name: 'Release 1.0', taskIds: [$task->getId()]),
                userId: $otherUser->getId(),
            );
            self::fail('Foreign task in payload must be rejected.');
        } catch (UnauthorizedTaskAccessException $exception) {
            self::assertSame(FailureRoleEnum::UnprocessablePayload, $exception->getRole());
        }
    }
}
