<?php

declare(strict_types=1);

namespace App\Tests\Application\UseCase\TaskGroup\Action;

use App\Application\Event\TaskGroup\TaskGroupRecalculationByGroupIdsRequestedEvent;
use App\Application\UseCase\TaskGroup\Action\TaskGroupCleanupOrphansUseCase;
use App\Shared\Utils\UidUtils;
use App\Tests\DatabaseTestCase;
use App\Tests\Support\Trait\Common\AssertMessengerTrait;
use App\Tests\Support\Trait\Common\DatabaseRawSqlTrait;

final class TaskGroupCleanupOrphansUseCaseTest extends DatabaseTestCase
{
    use AssertMessengerTrait;
    use DatabaseRawSqlTrait;

    public function testRemovesOrphanLinksAndQueuesGroupRecalculation(): void
    {
        $owner = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($owner->getId());
        $task = $this->bed->createTask($accountId, $owner->getId(), 'Existing task');
        $group = $this->bed->createTaskGroupForTask($accountId, $task->getId(), $owner->getId(), 'Existing group');
        $missingId = UidUtils::generateString();

        $this->rawExec(
            'INSERT INTO task_group_task (task_group_id, task_id) VALUES (CAST(:groupId AS uuid), CAST(:taskId AS uuid))',
            ['groupId' => $group->id, 'taskId' => $missingId],
        );
        $this->rawExec(
            'INSERT INTO task_group_task (task_group_id, task_id) VALUES (CAST(:groupId AS uuid), CAST(:taskId AS uuid))',
            ['groupId' => $missingId, 'taskId' => $task->getId()],
        );

        $this->bed->clear();

        $useCase = $this->bed->get(TaskGroupCleanupOrphansUseCase::class);
        self::assertSame(2, $useCase->execute());
        $this->bed->clear();

        self::assertSame(0, $this->rawCount(
            'SELECT COUNT(*) FROM task_group_task WHERE task_group_id = CAST(:id AS uuid) OR task_id = CAST(:id AS uuid)',
            ['id' => $missingId],
        ));
        self::assertSame(1, $this->rawCount(
            'SELECT COUNT(*) FROM task_group_task WHERE task_group_id = CAST(:groupId AS uuid) AND task_id = CAST(:taskId AS uuid)',
            ['groupId' => $group->id, 'taskId' => $task->getId()],
        ));

        $this->bed->relayOutbox();
        $this->assertDispatched(
            TaskGroupRecalculationByGroupIdsRequestedEvent::class,
            predicate: static fn (TaskGroupRecalculationByGroupIdsRequestedEvent $event): bool => $event->accountId === $accountId
                && in_array($group->id, $event->taskGroupIds, true),
        );

        self::assertSame(0, $useCase->execute());
    }

    public function testGroupsRecalculationEventsByAccount(): void
    {
        $owner = $this->bed->seedDefaultUser();
        $accountA = $this->bed->createAccountFor($owner->getId(), 'Account A');
        $accountB = $this->bed->createAccountFor($owner->getId(), 'Account B');

        $taskA = $this->bed->createTask($accountA, $owner->getId(), 'Task A');
        $taskB = $this->bed->createTask($accountB, $owner->getId(), 'Task B');
        $groupA = $this->bed->createTaskGroup($accountA, $owner->getId(), 'Group A');
        $groupB = $this->bed->createTaskGroup($accountB, $owner->getId(), 'Group B');
        $missingTaskId = UidUtils::generateString();

        $this->rawExec(
            'INSERT INTO task_group_task (task_group_id, task_id) VALUES (CAST(:groupId AS uuid), CAST(:taskId AS uuid))',
            ['groupId' => $groupA->id, 'taskId' => $missingTaskId],
        );
        $this->rawExec(
            'INSERT INTO task_group_task (task_group_id, task_id) VALUES (CAST(:groupId AS uuid), CAST(:taskId AS uuid))',
            ['groupId' => $groupB->id, 'taskId' => $missingTaskId],
        );

        $this->bed->clear();

        self::assertSame(2, $this->bed->get(TaskGroupCleanupOrphansUseCase::class)->execute());
        $this->bed->relayOutbox();

        $this->assertDispatched(
            TaskGroupRecalculationByGroupIdsRequestedEvent::class,
            times: 2,
            predicate: static fn (TaskGroupRecalculationByGroupIdsRequestedEvent $event): bool => ($event->accountId === $accountA && $event->taskGroupIds === [$groupA->id])
                || ($event->accountId === $accountB && $event->taskGroupIds === [$groupB->id]),
        );
        self::assertNotNull($this->bed->taskRepository()->findById($taskA->getId(), $accountA));
        self::assertNotNull($this->bed->taskRepository()->findById($taskB->getId(), $accountB));
    }

    public function testLinksToSoftDeletedTaskAreRemoved(): void
    {
        $owner = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($owner->getId());
        $task = $this->bed->createTask($accountId, $owner->getId(), 'Deleted task');
        $group = $this->bed->createTaskGroupForTask($accountId, $task->getId(), $owner->getId(), 'Existing group');
        $this->bed->run(fn () => $this->bed->taskRepository()->delete($task));

        $this->bed->clear();

        self::assertSame(1, $this->bed->get(TaskGroupCleanupOrphansUseCase::class)->execute());
        self::assertSame(
            0,
            $this->rawCount(
                'SELECT COUNT(*) FROM task_group_task WHERE task_group_id = CAST(:groupId AS uuid)',
                ['groupId' => $group->id],
            ),
        );
    }
}
