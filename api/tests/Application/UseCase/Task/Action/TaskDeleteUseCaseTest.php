<?php

declare(strict_types=1);

namespace App\Tests\Application\UseCase\Task\Action;

use App\Application\Enum\Task\TaskUserStatusEnum;
use App\Application\Event\TaskGroup\TaskGroupRecalculationByGroupIdsRequestedEvent;
use App\Application\Exception\Task\TaskNotFoundException;
use App\Application\Exception\Task\UnauthorizedTaskAccessException;
use App\Application\Model\Task\TaskUserModel;
use App\Application\UseCase\Task\Action\TaskDeleteUseCase;
use App\Infrastructure\Persistence\Doctrine\Entity\TaskEntity;
use App\Infrastructure\Persistence\Doctrine\Entity\TaskUserEntity;
use App\Infrastructure\Persistence\Doctrine\Utils\DoctrineUuidUtils;
use App\Tests\DatabaseTestCase;
use App\Tests\Support\Trait\Common\AssertMessengerTrait;
use App\Tests\Support\Trait\Common\IntValueTrait;
use App\Tests\Support\Trait\Tool\SqlQueryCaptureTrait;
use Doctrine\ORM\EntityManagerInterface;

final class TaskDeleteUseCaseTest extends DatabaseTestCase
{
    use AssertMessengerTrait;
    use IntValueTrait;
    use SqlQueryCaptureTrait;

    public function testOwnerDeletesTaskWithoutBeingParticipant(): void
    {
        $owner = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($owner->getId());
        $participant = $this->bed->createUser(email: 'participant@example.com');
        $this->bed->addAccountMember($accountId, $participant->getId());
        $task = $this->bed->createTask(
            $accountId,
            $owner->getId(),
            'Learn Symfony',
            users: [TaskUserModel::create($participant->getId(), TaskUserStatusEnum::Active)],
        );
        $taskId = $task->getId();

        $this->bed->get(TaskDeleteUseCase::class)->execute(
            taskId: $taskId,
            userId: $owner->getId(),
            accountId: $accountId,
        );

        $this->bed->clear();
        $this->assertNull($this->bed->findTaskById($taskId, $accountId));
        self::assertSame(1, $this->rawTaskRowCount($taskId));
        self::assertNotNull($this->rawDeletedAt($taskId));
    }

    public function testLocksTaskRootBeforeLinks(): void
    {
        $owner = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($owner->getId());
        $participant = $this->bed->createUser(email: 'participant-order@example.com');
        $this->bed->addAccountMember($accountId, $participant->getId());
        $task = $this->bed->createTask(
            accountId: $accountId,
            ownerId: $owner->getId(),
            name: 'Ordered delete',
            users: [TaskUserModel::create($participant->getId(), TaskUserStatusEnum::Active)],
        );
        $this->bed->createTaskGroupForTask($accountId, $task->getId(), $owner->getId(), 'Release');
        $this->bed->createAsset($accountId, $owner->getId(), 'Laptop', [$task->getId()]);

        $delete = $this->bed->get(TaskDeleteUseCase::class);

        $statements = $this->captureSql(fn () => $delete->execute(
            taskId: $task->getId(),
            userId: $owner->getId(),
            accountId: $accountId,
        ));

        $this->assertSqlOrder($statements, [
            'FOR UPDATE',
            'UPDATE tasks',
            'DELETE FROM task_users',
            'DELETE FROM task_group_task',
            'DELETE FROM asset_task',
            'SET deleted_at',
        ]);
    }

    public function testParticipantWhoIsNotOwnerCannotDelete(): void
    {
        $owner = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($owner->getId());
        $participant = $this->bed->createUser(email: 'participant@example.com');
        $this->bed->addAccountMember($accountId, $participant->getId());
        $task = $this->bed->createTask(
            $accountId,
            $owner->getId(),
            'Learn Symfony',
            users: [TaskUserModel::create($participant->getId(), TaskUserStatusEnum::Active)],
        );

        $this->expectException(UnauthorizedTaskAccessException::class);

        $this->bed->get(TaskDeleteUseCase::class)->execute(
            taskId: $task->getId(),
            userId: $participant->getId(),
            accountId: $accountId,
        );
    }

    public function testThrowsWhenDeletingAnotherUsersTask(): void
    {
        $owner = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($owner->getId());
        $task = $this->bed->createActiveTask($accountId, $owner->getId(), 'Owner task');
        $other = $this->bed->createUser(email: 'other@example.com');
        $this->bed->addAccountMember($accountId, $other->getId());

        $this->expectException(UnauthorizedTaskAccessException::class);

        $this->bed->get(TaskDeleteUseCase::class)->execute(
            taskId: $task->getId(),
            userId: $other->getId(),
            accountId: $accountId,
        );
    }

    public function testThrowsWhenDeletingTaskOfAnotherAccount(): void
    {
        $owner = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($owner->getId());
        $otherAccountId = $this->bed->createAccountFor($owner->getId(), 'Other account');
        $task = $this->bed->createActiveTask($otherAccountId, $owner->getId(), 'Foreign task');

        $this->expectException(TaskNotFoundException::class);

        $this->bed->get(TaskDeleteUseCase::class)->execute(
            taskId: $task->getId(),
            userId: $owner->getId(),
            accountId: $accountId,
        );
    }

    public function testDeleteRequestsRecalculationOfAffectedGroups(): void
    {
        $owner = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($owner->getId());
        $task = $this->bed->createActiveTask($accountId, $owner->getId(), 'Grouped task');
        $group = $this->bed->createTaskGroupForTask($accountId, $task->getId(), $owner->getId(), 'Release 1.0');

        $this->bed->get(TaskDeleteUseCase::class)->execute(
            taskId: $task->getId(),
            userId: $owner->getId(),
            accountId: $accountId,
        );

        $this->bed->relayOutbox();

        $this->assertDispatched(
            TaskGroupRecalculationByGroupIdsRequestedEvent::class,
            predicate: fn (TaskGroupRecalculationByGroupIdsRequestedEvent $event): bool => $event->accountId === $accountId
                && $event->taskGroupIds === [$group->getId()],
        );
    }

    public function testDeleteWithoutGroupsRequestsNoRecalculation(): void
    {
        $owner = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($owner->getId());
        $task = $this->bed->createActiveTask($accountId, $owner->getId(), 'Standalone task');

        $this->bed->get(TaskDeleteUseCase::class)->execute(
            taskId: $task->getId(),
            userId: $owner->getId(),
            accountId: $accountId,
        );

        $this->bed->relayOutbox();

        $this->assertDispatched(TaskGroupRecalculationByGroupIdsRequestedEvent::class, times: 0);
    }

    public function testDeleteDetachesTaskFromItsGroups(): void
    {
        $owner = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($owner->getId());
        $task = $this->bed->createActiveTask($accountId, $owner->getId(), 'Grouped task');
        $group = $this->bed->createTaskGroupForTask($accountId, $task->getId(), $owner->getId(), 'Release 1.0');

        $this->bed->get(TaskDeleteUseCase::class)->execute(
            taskId: $task->getId(),
            userId: $owner->getId(),
            accountId: $accountId,
        );

        $this->bed->clear();
        $this->assertFalse(
            $this->bed->taskGroupTaskLink()->contains($group->getId(), $task->getId()),
        );
    }

    public function testDeleteDetachesTaskFromItsAssets(): void
    {
        $owner = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($owner->getId());
        $task = $this->bed->createActiveTask($accountId, $owner->getId(), 'Task with asset');
        $asset = $this->bed->createAsset($accountId, $owner->getId(), 'Laptop', [$task->getId()]);

        $this->bed->get(TaskDeleteUseCase::class)->execute(
            taskId: $task->getId(),
            userId: $owner->getId(),
            accountId: $accountId,
        );

        $this->bed->clear();
        $view = $this->bed->assetRepository()->findView($asset->id, $accountId);
        $this->assertNotNull($view);
        $this->assertSame([], $view->taskIds);
    }

    public function testDeleteClearsChildrenParentAndRemovesTaskUsers(): void
    {
        $owner = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($owner->getId());
        $participant = $this->bed->createUser(email: 'participant-cleanup@example.com');
        $this->bed->addAccountMember($accountId, $participant->getId());
        $task = $this->bed->createTask(
            $accountId,
            $owner->getId(),
            'Parent task',
            users: [TaskUserModel::create($participant->getId(), TaskUserStatusEnum::Active)],
        );
        $child = $this->bed->createTask(
            $accountId,
            $owner->getId(),
            'Child task',
            parentId: $task->getId(),
        );
        $taskId = $task->getId();

        $this->bed->get(TaskDeleteUseCase::class)->execute(
            taskId: $taskId,
            userId: $owner->getId(),
            accountId: $accountId,
        );

        $this->bed->clear();

        $remainingChild = $this->bed->findTaskById($child->getId(), $accountId);
        self::assertNotNull($remainingChild);
        self::assertNull($remainingChild->parentId);

        $connection = $this->bed->get(EntityManagerInterface::class)->getConnection();
        $platform = $connection->getDatabasePlatform();
        $taskUsers = $connection->fetchOne(
            strtr(
                'SELECT COUNT(*) FROM {table} WHERE {task_id} = :taskId',
                [
                    '{table}' => TaskUserEntity::TABLE,
                    '{task_id}' => TaskUserEntity::COLUMN_TASK_ID,
                ],
            ),
            ['taskId' => DoctrineUuidUtils::toDatabaseValue($taskId, $platform)],
            ['taskId' => DoctrineUuidUtils::bindingType()],
        );
        self::assertSame(0, self::intValue($taskUsers));
    }

    private function rawTaskRowCount(string $taskId): int
    {
        $connection = $this->bed->get(EntityManagerInterface::class)->getConnection();
        $platform = $connection->getDatabasePlatform();
        $count = $connection->fetchOne(
            strtr(
                'SELECT COUNT(*) FROM {table} WHERE {id} = :id',
                [
                    '{table}' => TaskEntity::TABLE,
                    '{id}' => TaskEntity::COLUMN_ID,
                ],
            ),
            ['id' => DoctrineUuidUtils::toDatabaseValue($taskId, $platform)],
            ['id' => DoctrineUuidUtils::bindingType()],
        );

        return self::intValue($count);
    }

    private function rawDeletedAt(string $taskId): mixed
    {
        $connection = $this->bed->get(EntityManagerInterface::class)->getConnection();
        $platform = $connection->getDatabasePlatform();

        return $connection->fetchOne(
            strtr(
                'SELECT {deleted_at} FROM {table} WHERE {id} = :id',
                [
                    '{table}' => TaskEntity::TABLE,
                    '{deleted_at}' => TaskEntity::COLUMN_DELETED_AT,
                    '{id}' => TaskEntity::COLUMN_ID,
                ],
            ),
            ['id' => DoctrineUuidUtils::toDatabaseValue($taskId, $platform)],
            ['id' => DoctrineUuidUtils::bindingType()],
        );
    }
}
