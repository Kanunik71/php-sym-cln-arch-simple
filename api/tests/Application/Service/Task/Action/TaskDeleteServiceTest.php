<?php

declare(strict_types=1);

namespace App\Tests\Application\Service\Task\Action;

use App\Application\Enum\Task\TaskUserStatusEnum;
use App\Application\Event\TaskGroup\TaskGroupRecalculationByGroupIdsRequestedEvent;
use App\Application\Exception\Task\UnauthorizedTaskAccessException;
use App\Application\Model\Task\TaskUserModel;
use App\Application\Service\Task\Action\TaskDeleteService;
use App\Tests\DatabaseTestCase;
use App\Tests\Support\Trait\Common\AssertMessengerTrait;

final class TaskDeleteServiceTest extends DatabaseTestCase
{
    use AssertMessengerTrait;

    public function testOwnerDeletesTaskWithoutBeingParticipant(): void
    {
        $owner = $this->bed->seedDefaultUser();
        $participant = $this->bed->createUser(email: 'participant@example.com');
        $task = $this->bed->createTask(
            ownerId: $owner->getId(),
            name: 'Learn Symfony',
            users: [TaskUserModel::create($participant->getId(), TaskUserStatusEnum::Active)],
        );
        $taskId = $task->getId();

        $this->bed->get(TaskDeleteService::class)->execute(taskId: $taskId, userId: $owner->getId());

        $this->bed->clear();
        $this->assertNull($this->bed->findTaskById($taskId));
    }

    public function testParticipantWhoIsNotOwnerCannotDelete(): void
    {
        $owner = $this->bed->seedDefaultUser();
        $participant = $this->bed->createUser(email: 'participant@example.com');
        $task = $this->bed->createTask(
            ownerId: $owner->getId(),
            name: 'Learn Symfony',
            users: [TaskUserModel::create($participant->getId(), TaskUserStatusEnum::Active)],
        );

        $this->expectException(UnauthorizedTaskAccessException::class);

        $this->bed->get(TaskDeleteService::class)->execute(
            taskId: $task->getId(),
            userId: $participant->getId(),
        );
    }

    public function testThrowsWhenDeletingAnotherUsersTask(): void
    {
        $owner = $this->bed->seedDefaultUser();
        $task = $this->bed->createActiveTask($owner->getId(), 'Owner task');
        $other = $this->bed->createUser(email: 'other@example.com');

        $this->expectException(UnauthorizedTaskAccessException::class);

        $this->bed->get(TaskDeleteService::class)->execute(taskId: $task->getId(), userId: $other->getId());
    }

    public function testDeleteRequestsRecalculationOfAffectedGroups(): void
    {
        $owner = $this->bed->seedDefaultUser();
        $task = $this->bed->createActiveTask($owner->getId(), 'Grouped task');
        $group = $this->bed->createTaskGroupForTask($task->getId(), $owner->getId(), 'Release 1.0');

        $this->bed->get(TaskDeleteService::class)->execute(
            taskId: $task->getId(),
            userId: $owner->getId(),
        );

        $this->bed->relayOutbox();

        $this->assertDispatched(
            TaskGroupRecalculationByGroupIdsRequestedEvent::class,
            predicate: fn (TaskGroupRecalculationByGroupIdsRequestedEvent $event): bool => $event->taskGroupIds === [$group->getId()],
        );
    }

    public function testDeleteWithoutGroupsRequestsNoRecalculation(): void
    {
        $owner = $this->bed->seedDefaultUser();
        $task = $this->bed->createActiveTask($owner->getId(), 'Standalone task');

        $this->bed->get(TaskDeleteService::class)->execute(
            taskId: $task->getId(),
            userId: $owner->getId(),
        );

        $this->bed->relayOutbox();

        $this->assertDispatched(TaskGroupRecalculationByGroupIdsRequestedEvent::class, times: 0);
    }

    public function testDeleteDetachesTaskFromItsGroups(): void
    {
        $owner = $this->bed->seedDefaultUser();
        $task = $this->bed->createActiveTask($owner->getId(), 'Grouped task');
        $group = $this->bed->createTaskGroupForTask($task->getId(), $owner->getId(), 'Release 1.0');

        $this->bed->get(TaskDeleteService::class)->execute(
            taskId: $task->getId(),
            userId: $owner->getId(),
        );

        $this->bed->clear();
        $this->assertFalse(
            $this->bed->taskGroupTaskLink()->contains($group->getId(), $task->getId()),
        );
    }

    public function testDeleteDetachesTaskFromItsAssets(): void
    {
        $owner = $this->bed->seedDefaultUser();
        $task = $this->bed->createActiveTask($owner->getId(), 'Task with asset');
        $asset = $this->bed->createAssetForTask($task->getId(), $owner->getId(), 'Laptop');

        $this->bed->get(TaskDeleteService::class)->execute(
            taskId: $task->getId(),
            userId: $owner->getId(),
        );

        $this->bed->clear();
        $this->assertFalse(
            $this->bed->assetTaskLink()->belongsToTask($asset->id, $task->getId()),
        );
    }
}
