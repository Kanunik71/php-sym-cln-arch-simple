<?php

declare(strict_types=1);

namespace App\Tests\Application\UseCase\Task\Action;

use App\Application\Enum\Task\TaskUserStatusEnum;
use App\Application\Event\TaskGroup\TaskGroupRecalculationByGroupIdsRequestedEvent;
use App\Application\Exception\Task\UnauthorizedTaskAccessException;
use App\Application\Model\Task\TaskUserModel;
use App\Application\UseCase\Task\Action\TaskDeleteUseCase;
use App\Infrastructure\Persistence\Doctrine\Entity\TaskUserEntity;
use App\Infrastructure\Persistence\Doctrine\Utils\DoctrineUuidUtils;
use App\Tests\DatabaseTestCase;
use App\Tests\Support\Trait\Common\AssertMessengerTrait;
use App\Tests\Support\Trait\Common\IntValueTrait;
use Doctrine\ORM\EntityManagerInterface;

final class TaskDeleteUseCaseTest extends DatabaseTestCase
{
    use AssertMessengerTrait;
    use IntValueTrait;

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

        $this->bed->get(TaskDeleteUseCase::class)->execute(taskId: $taskId, userId: $owner->getId());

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

        $this->bed->get(TaskDeleteUseCase::class)->execute(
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

        $this->bed->get(TaskDeleteUseCase::class)->execute(taskId: $task->getId(), userId: $other->getId());
    }

    public function testDeleteRequestsRecalculationOfAffectedGroups(): void
    {
        $owner = $this->bed->seedDefaultUser();
        $task = $this->bed->createActiveTask($owner->getId(), 'Grouped task');
        $group = $this->bed->createTaskGroupForTask($task->getId(), $owner->getId(), 'Release 1.0');

        $this->bed->get(TaskDeleteUseCase::class)->execute(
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

        $this->bed->get(TaskDeleteUseCase::class)->execute(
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

        $this->bed->get(TaskDeleteUseCase::class)->execute(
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

        $this->bed->get(TaskDeleteUseCase::class)->execute(
            taskId: $task->getId(),
            userId: $owner->getId(),
        );

        $this->bed->clear();
        $view = $this->bed->assetRepository()->findView($asset->id);
        $this->assertNotNull($view);
        $this->assertSame([], $view->taskIds);
    }

    public function testDeleteClearsChildrenParentAndRemovesTaskUsers(): void
    {
        $owner = $this->bed->seedDefaultUser();
        $participant = $this->bed->createUser(email: 'participant-cleanup@example.com');
        $task = $this->bed->createTask(
            ownerId: $owner->getId(),
            name: 'Parent task',
            users: [TaskUserModel::create($participant->getId(), TaskUserStatusEnum::Active)],
        );
        $child = $this->bed->createTask(
            ownerId: $owner->getId(),
            name: 'Child task',
            parentId: $task->getId(),
        );
        $taskId = $task->getId();

        $this->bed->get(TaskDeleteUseCase::class)->execute(
            taskId: $taskId,
            userId: $owner->getId(),
        );

        $this->bed->clear();

        $remainingChild = $this->bed->findTaskById($child->getId());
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
}
