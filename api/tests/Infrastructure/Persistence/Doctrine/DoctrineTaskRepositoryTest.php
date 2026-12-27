<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Persistence\Doctrine;

use App\Application\Enum\Task\TaskUserStatusEnum;
use App\Application\Model\Task\TaskUserModel;
use App\Tests\DatabaseTestCase;

final class DoctrineTaskRepositoryTest extends DatabaseTestCase
{
    public function testSavingSameTaskUsersTwiceDoesNotDuplicateRows(): void
    {
        $owner = $this->bed->seedDefaultUser();
        $participant = $this->bed->createUser(email: 'task-user-sync@example.com');
        $task = $this->bed->createTask(
            ownerId: $owner->getId(),
            name: 'Task with participant',
            users: [TaskUserModel::create($participant->getId(), TaskUserStatusEnum::Active)],
        );
        $taskId = $task->getId();

        foreach ([1, 2] as $attempt) {
            $this->bed->run(function () use ($taskId): void {
                $taskModel = $this->bed->findTaskById($taskId);
                self::assertNotNull($taskModel);
                $users = $this->bed->taskRepository()->listUsers($taskId);
                $this->bed->taskRepository()->save($taskModel, $users);
            });
        }

        $this->bed->clear();
        $users = $this->bed->taskRepository()->listUsers($taskId);
        self::assertCount(1, $users);
        self::assertSame($participant->getId(), $users[0]->userId);
        self::assertSame(TaskUserStatusEnum::Active, $users[0]->status);
    }
}
