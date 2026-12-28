<?php

declare(strict_types=1);

namespace App\Tests\Application\UseCase\Task\Action;

use App\Application\Enum\Task\TaskStatusEnum;
use App\Application\Event\Task\TaskCreatedEvent;
use App\Application\Exception\FailureRoleEnum;
use App\Application\Exception\Task\TaskNotFoundException;
use App\Application\Model\Common\PaginationModel;
use App\Application\Model\Task\Action\TaskCreateModel;
use App\Application\UseCase\Task\Action\TaskCreateUseCase;
use App\Application\UseCase\Task\Query\TaskListQueryUseCase;
use App\Shared\Utils\UidUtils;
use App\Tests\DatabaseTestCase;
use App\Tests\Support\Trait\Common\AssertMessengerTrait;
use App\Tests\Support\Trait\Model\AssertsTaskModelTrait;

final class TaskCreateUseCaseTest extends DatabaseTestCase
{
    use AssertMessengerTrait;
    use AssertsTaskModelTrait;

    public function testCreatesTask(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $create = new TaskCreateModel(name: 'Learn Symfony');

        $createTask = $this->bed->get(TaskCreateUseCase::class);

        $result = $createTask->execute($create, userId: $user->getId(), accountId: $accountId);

        $this->assertSame($create->name, $result->name);
        $this->assertSame(TaskStatusEnum::Initial, $result->status);
        $this->assertSame($user->getId(), $result->ownerId);
        $this->assertSame([], $result->users);
        $this->assertNull($result->estimateTime);
        $this->assertNull($result->parentId);
        $this->assertNotEmpty($result->id);

        $this->bed->relayOutbox();

        $this->assertDispatched(
            TaskCreatedEvent::class,
            predicate: fn (TaskCreatedEvent $event): bool => $event->taskId === $result->id
                && $event->accountId === $accountId
                && $event->name === $create->name
                && $event->estimateTime === $create->estimateTime
                && $event->parentId === $create->parentId,
        );

        $this->bed->clear();
        $persisted = $this->bed->findTaskById($result->id, $accountId);
        $this->assertNotNull($persisted);
        $this->assertSame($accountId, $persisted->accountId);
        $this->assertTaskModelMatches($persisted, $result);
    }

    public function testCreatedOpenTaskAppearsInList(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $listTasks = $this->bed->get(TaskListQueryUseCase::class);
        $createTask = $this->bed->get(TaskCreateUseCase::class);
        $pagination = new PaginationModel(page: 1, perPage: 20);

        $this->assertSame(0, $listTasks->execute(accountId: $accountId, userId: $user->getId(), pagination: $pagination)->total);

        $result = $createTask->execute(
            new TaskCreateModel(name: 'Cached refresh'),
            userId: $user->getId(),
            accountId: $accountId,
        );

        $page = $listTasks->execute(accountId: $accountId, userId: $user->getId(), pagination: $pagination);

        $this->assertCount(1, $page->items);
        $this->assertSame($result->id, $page->items[0]->id);
        $this->assertSame($result->name, $page->items[0]->name);
    }

    public function testCreatesChildTaskWithParentId(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $parentTask = $this->bed->createTask($accountId, $user->getId(), 'Parent task');

        $create = new TaskCreateModel(
            name: 'Child task',
            parentId: $parentTask->getId(),
        );

        $createTask = $this->bed->get(TaskCreateUseCase::class);

        $result = $createTask->execute($create, userId: $user->getId(), accountId: $accountId);

        $this->assertSame($create->name, $result->name);
        $this->assertSame($create->parentId, $result->parentId);

        $this->bed->relayOutbox();

        $this->assertDispatched(
            TaskCreatedEvent::class,
            predicate: fn (TaskCreatedEvent $event): bool => $event->taskId === $result->id
                && $event->parentId === $parentTask->getId(),
        );
    }

    public function testThrowsWhenParentUnknown(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $createTask = $this->bed->get(TaskCreateUseCase::class);

        $this->expectException(TaskNotFoundException::class);

        $createTask->execute(
            new TaskCreateModel(name: 'Orphan child', parentId: UidUtils::nil()),
            userId: $user->getId(),
            accountId: $accountId,
        );
    }

    public function testThrowsWhenParentBelongsToAnotherAccount(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $otherAccountId = $this->bed->createAccountFor($user->getId(), 'Other account');
        $parentTask = $this->bed->createTask($otherAccountId, $user->getId(), 'Foreign parent');
        $createTask = $this->bed->get(TaskCreateUseCase::class);

        try {
            $createTask->execute(
                new TaskCreateModel(name: 'Child task', parentId: $parentTask->getId()),
                userId: $user->getId(),
                accountId: $accountId,
            );
            self::fail('Foreign parent must be rejected.');
        } catch (TaskNotFoundException $exception) {
            self::assertSame(FailureRoleEnum::UnprocessablePayload, $exception->getRole());
        }
    }

    public function testCreatesChildTaskWithParentOwnedByAnotherMember(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $otherUser = $this->bed->createUser(email: 'other@example.com');
        $this->bed->addAccountMember($accountId, $otherUser->getId());
        $parentTask = $this->bed->createTask($accountId, $otherUser->getId(), 'Foreign parent');

        $createTask = $this->bed->get(TaskCreateUseCase::class);

        $result = $createTask->execute(
            new TaskCreateModel(name: 'Child task', parentId: $parentTask->getId()),
            userId: $user->getId(),
            accountId: $accountId,
        );

        $this->assertSame($parentTask->getId(), $result->parentId);
        $this->assertSame($user->getId(), $result->ownerId);
    }
}
