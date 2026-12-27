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
        $task = $this->bed->createTask(ownerId: $owner->getId(), name: 'Existing task');
        $group = $this->bed->createTaskGroupForTask($task->getId(), $owner->getId(), 'Existing group');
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
            predicate: static fn (TaskGroupRecalculationByGroupIdsRequestedEvent $event): bool => in_array($group->id, $event->taskGroupIds, true),
        );

        self::assertSame(0, $useCase->execute());
    }
}
