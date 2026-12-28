<?php

declare(strict_types=1);

namespace App\Tests\Application\UseCase\TaskGroup\Action;

use App\Application\Exception\TaskGroup\TaskGroupNotFoundException;
use App\Application\Exception\TaskGroup\UnauthorizedTaskGroupAccessException;
use App\Application\UseCase\TaskGroup\Action\TaskGroupDeleteUseCase;
use App\Infrastructure\Persistence\Doctrine\Entity\TaskGroupEntity;
use App\Infrastructure\Persistence\Doctrine\Utils\DoctrineUuidUtils;
use App\Tests\DatabaseTestCase;
use App\Tests\Support\Trait\Common\IntValueTrait;
use Doctrine\ORM\EntityManagerInterface;

final class TaskGroupDeleteUseCaseTest extends DatabaseTestCase
{
    use IntValueTrait;

    public function testDeletesTaskGroup(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $task = $this->bed->createTask($accountId, $user->getId(), 'Build feature');
        $group = $this->bed->createTaskGroupForTask($accountId, $task->getId(), $user->getId(), 'Release 1.0');
        $groupId = $group->getId();

        $deleteTaskGroup = $this->bed->get(TaskGroupDeleteUseCase::class);

        $deleteTaskGroup->execute(
            userId: $user->getId(),
            taskId: $task->getId(),
            taskGroupId: $groupId,
            accountId: $accountId,
        );

        $this->bed->clear();
        $this->assertNull($this->bed->findTaskGroupById($groupId, $accountId));

        $connection = $this->bed->get(EntityManagerInterface::class)->getConnection();
        $platform = $connection->getDatabasePlatform();
        $links = $connection->fetchOne(
            strtr(
                'SELECT COUNT(*) FROM {table} WHERE {task_group_id} = :groupId',
                [
                    '{table}' => TaskGroupEntity::JOIN_TABLE_TASK,
                    '{task_group_id}' => TaskGroupEntity::JOIN_COLUMN_TASK_GROUP_ID,
                ],
            ),
            ['groupId' => DoctrineUuidUtils::toDatabaseValue($groupId, $platform)],
            ['groupId' => DoctrineUuidUtils::bindingType()],
        );
        $this->assertSame(0, self::intValue($links));

        $deletedAt = $connection->fetchOne(
            strtr(
                'SELECT {deleted_at} FROM {table} WHERE {id} = :id',
                [
                    '{deleted_at}' => TaskGroupEntity::COLUMN_DELETED_AT,
                    '{table}' => TaskGroupEntity::TABLE,
                    '{id}' => TaskGroupEntity::COLUMN_ID,
                ],
            ),
            ['id' => DoctrineUuidUtils::toDatabaseValue($groupId, $platform)],
            ['id' => DoctrineUuidUtils::bindingType()],
        );
        self::assertNotNull($deletedAt);
    }

    public function testRejectsNonOwner(): void
    {
        $owner = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($owner->getId());
        $otherUser = $this->bed->createUser();
        $this->bed->addAccountMember($accountId, $otherUser->getId());
        $task = $this->bed->createTask($accountId, $owner->getId(), 'Build feature');
        $group = $this->bed->createTaskGroupForTask($accountId, $task->getId(), $owner->getId(), 'Release 1.0');

        $deleteTaskGroup = $this->bed->get(TaskGroupDeleteUseCase::class);

        $this->expectException(UnauthorizedTaskGroupAccessException::class);

        $deleteTaskGroup->execute(
            userId: $otherUser->getId(),
            taskId: $task->getId(),
            taskGroupId: $group->getId(),
            accountId: $accountId,
        );
    }

    public function testThrowsWhenTaskIsNotInGroup(): void
    {
        $owner = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($owner->getId());
        $groupedTask = $this->bed->createTask($accountId, $owner->getId(), 'Grouped task');
        $otherTask = $this->bed->createTask($accountId, $owner->getId(), 'Other task');
        $group = $this->bed->createTaskGroupForTask($accountId, $groupedTask->getId(), $owner->getId(), 'Release 1.0');

        $this->expectException(TaskGroupNotFoundException::class);

        $this->bed->get(TaskGroupDeleteUseCase::class)->execute(
            userId: $owner->getId(),
            taskId: $otherTask->getId(),
            taskGroupId: $group->getId(),
            accountId: $accountId,
        );
    }
}
