<?php

declare(strict_types=1);

namespace App\Tests\Application\UseCase\Task\Action;

use App\Application\UseCase\Task\Action\TaskCleanupOrphansUseCase;
use App\Shared\Utils\UidUtils;
use App\Tests\DatabaseTestCase;
use App\Tests\Support\Trait\Common\DatabaseRawSqlTrait;

final class TaskCleanupOrphansUseCaseTest extends DatabaseTestCase
{
    use DatabaseRawSqlTrait;

    public function testRemovesOrphanTaskUsersAndClearsMissingParents(): void
    {
        $owner = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($owner->getId());
        $task = $this->bed->createTask($accountId, $owner->getId(), 'Existing task');
        $child = $this->bed->createTask($accountId, $owner->getId(), 'Child task');
        $missingId = UidUtils::generateString();

        $this->rawExec(
            'INSERT INTO task_users (id, task_id, user_id, status) VALUES (CAST(:id AS uuid), CAST(:taskId AS uuid), CAST(:userId AS uuid), :status)',
            [
                'id' => UidUtils::generateString(),
                'taskId' => $missingId,
                'userId' => $owner->getId(),
                'status' => 'Initial',
            ],
        );
        $this->rawExec(
            'INSERT INTO task_users (id, task_id, user_id, status) VALUES (CAST(:id AS uuid), CAST(:taskId AS uuid), CAST(:userId AS uuid), :status)',
            [
                'id' => UidUtils::generateString(),
                'taskId' => $task->getId(),
                'userId' => UidUtils::generateString(),
                'status' => 'Initial',
            ],
        );
        $this->rawExec(
            'UPDATE tasks SET parent_id = CAST(:missing AS uuid) WHERE id = CAST(:id AS uuid)',
            ['missing' => $missingId, 'id' => $child->getId()],
        );

        $this->bed->clear();

        $useCase = $this->bed->get(TaskCleanupOrphansUseCase::class);
        self::assertSame(3, $useCase->execute());
        $this->bed->clear();

        self::assertSame(0, $this->rawCount(
            'SELECT COUNT(*) FROM task_users WHERE task_id = CAST(:id AS uuid) OR user_id = CAST(:id AS uuid)',
            ['id' => $missingId],
        ));

        $childAfter = $this->bed->findTaskById($child->getId(), $accountId);
        self::assertNotNull($childAfter);
        self::assertNull($childAfter->parentId);
        self::assertNotNull($this->bed->findTaskById($task->getId(), $accountId));
        self::assertSame(0, $useCase->execute());
    }
}
