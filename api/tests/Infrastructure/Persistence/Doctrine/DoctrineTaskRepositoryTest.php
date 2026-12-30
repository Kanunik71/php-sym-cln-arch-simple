<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Persistence\Doctrine;

use App\Application\Enum\Task\TaskUserStatusEnum;
use App\Application\Model\Common\PaginationModel;
use App\Application\Model\Task\TaskUserModel;
use App\Application\Port\Task\TaskLockInterface;
use App\Infrastructure\Persistence\Doctrine\Entity\TaskEntity;
use App\Infrastructure\Persistence\Doctrine\Utils\DoctrineUuidUtils;
use App\Tests\DatabaseTestCase;
use App\Tests\Support\Trait\Common\IntValueTrait;
use App\Tests\Support\Trait\Tool\SqlQueryCaptureTrait;
use Doctrine\ORM\EntityManagerInterface;

final class DoctrineTaskRepositoryTest extends DatabaseTestCase
{
    use IntValueTrait;
    use SqlQueryCaptureTrait;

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

    public function testListViewPageQueryCountIsFixedRegardlessOfTaskCount(): void
    {
        $owner = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($owner->getId());
        $this->bed->createActiveTask($accountId, $owner->getId(), 'First task');
        $this->bed->clear();
        $repository = $this->bed->taskRepository();
        $pagination = new PaginationModel(page: 1, perPage: 10);

        $firstStatements = $this->captureSql(
            fn () => $repository->listViewPageByUserId($accountId, $owner->getId(), $pagination),
        );

        $this->bed->createActiveTask($accountId, $owner->getId(), 'Second task');
        $this->bed->createActiveTask($accountId, $owner->getId(), 'Third task');
        $this->bed->clear();

        $manyStatements = $this->captureSql(
            fn () => $repository->listViewPageByUserId($accountId, $owner->getId(), $pagination),
        );

        self::assertCount(count($firstStatements), $manyStatements);
        self::assertCount(1, preg_grep('/FROM tasks t LEFT JOIN task_users/', $manyStatements) ?: []);
    }

    public function testListUsersByTaskIdsUsesSingleQueryAndReturnsStatuses(): void
    {
        $owner = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($owner->getId());
        $participant = $this->bed->createUser(email: 'participant-list@example.com');
        $this->bed->addAccountMember($accountId, $participant->getId());
        $taskA = $this->bed->createTask(
            $accountId,
            $owner->getId(),
            'Task A',
            users: [
                TaskUserModel::create($owner->getId(), TaskUserStatusEnum::Active),
                TaskUserModel::create($participant->getId(), TaskUserStatusEnum::Initial),
            ],
        );
        $taskB = $this->bed->createTask(
            $accountId,
            $owner->getId(),
            'Task B',
            users: [TaskUserModel::create($owner->getId(), TaskUserStatusEnum::Finished)],
        );
        $taskC = $this->bed->createTask($accountId, $owner->getId(), 'Task C');
        $this->bed->clear();
        $repository = $this->bed->taskRepository();

        $usersByTaskId = [];

        $statements = $this->captureSql(function () use ($repository, $taskA, $taskB, $taskC, &$usersByTaskId): void {
            $usersByTaskId = $repository->listUsersByTaskIds([
                $taskA->getId(),
                $taskB->getId(),
                $taskC->getId(),
            ]);
        });

        self::assertCount(1, $statements);
        self::assertSame([$taskA->getId(), $taskB->getId(), $taskC->getId()], array_keys($usersByTaskId));
        self::assertSame([], $usersByTaskId[$taskC->getId()]);

        $statusesByTaskAndUser = [];
        foreach ($usersByTaskId as $taskId => $users) {
            foreach ($users as $user) {
                $statusesByTaskAndUser[$taskId][$user->userId] = $user->status;
            }
        }

        self::assertSame([
            $taskA->getId() => [
                $owner->getId() => TaskUserStatusEnum::Active,
                $participant->getId() => TaskUserStatusEnum::Initial,
            ],
            $taskB->getId() => [
                $owner->getId() => TaskUserStatusEnum::Finished,
            ],
        ], $statusesByTaskAndUser);

        $listStatements = $this->captureSql(
            fn () => $repository->listUsers($taskA->getId()),
        );

        self::assertCount(1, $listStatements);
        self::assertCount(2, $repository->listUsers($taskA->getId()));

        $taskLock = $this->bed->get(TaskLockInterface::class);
        self::assertInstanceOf(TaskLockInterface::class, $taskLock);
        $locked = $this->bed->run(
            fn (): array => $taskLock->lockUsersForKeyShareByTaskIds(
                [$taskA->getId(), $taskB->getId(), $taskC->getId()],
                $accountId,
            ),
        );

        self::assertSame([$taskA->getId(), $taskB->getId(), $taskC->getId()], array_keys($locked));
        self::assertCount(2, $locked[$taskA->getId()]);
        self::assertCount(1, $locked[$taskB->getId()]);
        self::assertSame([], $locked[$taskC->getId()]);
    }

    public function testDeletedTaskReturnsNoParticipants(): void
    {
        $owner = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($owner->getId());
        $task = $this->bed->createActiveTask($accountId, $owner->getId(), 'Task to delete');
        $this->bed->run(fn () => $this->bed->taskRepository()->delete($task));
        $this->bed->clear();
        $repository = $this->bed->taskRepository();

        self::assertSame([], $repository->listUsers($task->getId()));
        self::assertSame([], $repository->listUsersByTaskIds([$task->getId()]));
    }
}
