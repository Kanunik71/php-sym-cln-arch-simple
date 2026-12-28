<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Persistence\Doctrine;

use App\Application\Enum\Task\TaskUserStatusEnum;
use App\Application\Model\Task\TaskUserModel;
use App\Infrastructure\Persistence\Doctrine\Entity\TaskEntity;
use App\Infrastructure\Persistence\Doctrine\Utils\DoctrineUuidUtils;
use App\Tests\DatabaseTestCase;
use App\Tests\Support\Trait\Common\IntValueTrait;
use Doctrine\ORM\EntityManagerInterface;

final class DoctrineTaskRepositoryTest extends DatabaseTestCase
{
    use IntValueTrait;

    public function testSavingSameTaskUsersTwiceDoesNotDuplicateRows(): void
    {
        $owner = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($owner->getId());
        $participant = $this->bed->createUser(email: 'task-user-sync@example.com');
        $this->bed->addAccountMember($accountId, $participant->getId());
        $task = $this->bed->createTask(
            $accountId,
            $owner->getId(),
            'Task with participant',
            users: [TaskUserModel::create($participant->getId(), TaskUserStatusEnum::Active)],
        );
        $taskId = $task->getId();

        foreach ([1, 2] as $attempt) {
            $this->bed->run(function () use ($taskId, $accountId): void {
                $taskModel = $this->bed->findTaskById($taskId, $accountId);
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

    public function testFindByIdIsScopedToAccountAndHidesSoftDeletedRows(): void
    {
        $owner = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($owner->getId());
        $otherAccountId = $this->bed->createAccountFor($owner->getId(), 'Other account');
        $task = $this->bed->createTask($accountId, $owner->getId(), 'Task');

        self::assertNotNull($this->bed->taskRepository()->findById($task->getId(), $accountId));
        self::assertNull($this->bed->taskRepository()->findById($task->getId(), $otherAccountId));

        $this->bed->run(fn () => $this->bed->taskRepository()->delete($task));
        $this->bed->clear();

        self::assertNull($this->bed->taskRepository()->findById($task->getId(), $accountId));

        $connection = $this->bed->get(EntityManagerInterface::class)->getConnection();
        $platform = $connection->getDatabasePlatform();
        $deletedAt = $connection->fetchOne(
            strtr(
                'SELECT {deleted_at} FROM {table} WHERE {id} = :id',
                [
                    '{deleted_at}' => TaskEntity::COLUMN_DELETED_AT,
                    '{table}' => TaskEntity::TABLE,
                    '{id}' => TaskEntity::COLUMN_ID,
                ],
            ),
            ['id' => DoctrineUuidUtils::toDatabaseValue($task->getId(), $platform)],
            ['id' => DoctrineUuidUtils::bindingType()],
        );

        self::assertNotNull($deletedAt);
    }

    public function testDeleteUsersByUserIdAndAccountIdOnlyTouchesThatAccount(): void
    {
        $owner = $this->bed->seedDefaultUser();
        $accountA = $this->bed->createAccountFor($owner->getId(), 'Account A');
        $accountB = $this->bed->createAccountFor($owner->getId(), 'Account B');
        $taskA = $this->bed->createActiveTask($accountA, $owner->getId(), 'Task A');
        $taskB = $this->bed->createActiveTask($accountB, $owner->getId(), 'Task B');

        $this->bed->run(fn () => $this->bed->taskRepository()->deleteUsersByUserIdAndAccountId(
            $owner->getId(),
            $accountA,
        ));
        $this->bed->clear();

        self::assertSame([], $this->bed->taskRepository()->listUsers($taskA->getId()));
        self::assertCount(1, $this->bed->taskRepository()->listUsers($taskB->getId()));

        $count = $this->bed->get(EntityManagerInterface::class)->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM task_users WHERE user_id = CAST(:userId AS uuid)',
            ['userId' => $owner->getId()],
        );
        self::assertSame(1, self::intValue($count));
    }
}
