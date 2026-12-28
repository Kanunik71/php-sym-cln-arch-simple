<?php

declare(strict_types=1);

namespace App\Tests\Application\UseCase\Task\Query;

use App\Application\Enum\Task\TaskStatusEnum;
use App\Application\Model\Common\PaginationModel;
use App\Application\UseCase\Task\Query\TaskListQueryUseCase;
use App\Tests\DatabaseTestCase;
use App\Tests\Support\Trait\Model\AssertsTaskModelTrait;
use DateTimeImmutable;

final class TaskListQueryUseCaseTest extends DatabaseTestCase
{
    use AssertsTaskModelTrait;

    public function testReturnsMappedTasks(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $task = $this->bed->createTask($accountId, $user->getId(), 'Learn Symfony');

        $listTasks = $this->bed->get(TaskListQueryUseCase::class);

        $page = $listTasks->execute(
            accountId: $accountId,
            userId: $user->getId(),
            pagination: new PaginationModel(page: 1, perPage: 20),
        );

        $this->assertSame(1, $page->total);
        $this->assertSame(1, $page->page);
        $this->assertSame(20, $page->perPage);
        $this->assertCount(1, $page->items);
        $this->assertSame('Learn Symfony', $page->items[0]->name);
        $this->assertTaskModelMatches($task, $page->items[0]);
    }

    public function testPaginatesByCreatedAtThenId(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $older = $this->bed->createTask(
            $accountId,
            $user->getId(),
            'Older',
            createdAt: new DateTimeImmutable('2026-01-01 00:00:00'),
        );
        $newer = $this->bed->createTask(
            $accountId,
            $user->getId(),
            'Newer',
            createdAt: new DateTimeImmutable('2026-02-01 00:00:00'),
        );

        $listTasks = $this->bed->get(TaskListQueryUseCase::class);

        $first = $listTasks->execute(
            accountId: $accountId,
            userId: $user->getId(),
            pagination: new PaginationModel(page: 1, perPage: 1),
        );
        $second = $listTasks->execute(
            accountId: $accountId,
            userId: $user->getId(),
            pagination: new PaginationModel(page: 2, perPage: 1),
        );

        $this->assertSame(2, $first->total);
        $this->assertSame([$newer->getId()], array_map(static fn ($item) => $item->id, $first->items));
        $this->assertSame([$older->getId()], array_map(static fn ($item) => $item->id, $second->items));
    }

    public function testIncludesFinishedTasks(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $task = $this->bed->createFinishedTask($accountId, $user->getId(), 'Done');

        $page = $this->bed->get(TaskListQueryUseCase::class)->execute(
            accountId: $accountId,
            userId: $user->getId(),
            pagination: new PaginationModel(page: 1, perPage: 20),
        );

        $this->assertSame(1, $page->total);
        $this->assertSame($task->getId(), $page->items[0]->id);
        $this->assertSame(TaskStatusEnum::Finished, $page->items[0]->status);
    }

    public function testExcludesTasksOfAnotherAccount(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $otherAccountId = $this->bed->createAccountFor($user->getId(), 'Other account');
        $this->bed->createTask($accountId, $user->getId(), 'Own task');
        $this->bed->createTask($otherAccountId, $user->getId(), 'Foreign task');

        $page = $this->bed->get(TaskListQueryUseCase::class)->execute(
            accountId: $accountId,
            userId: $user->getId(),
            pagination: new PaginationModel(page: 1, perPage: 20),
        );

        $this->assertSame(1, $page->total);
        $this->assertSame('Own task', $page->items[0]->name);
    }

    public function testExcludesSoftDeletedTasks(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $task = $this->bed->createTask($accountId, $user->getId(), 'Deleted task');
        $this->bed->run(fn () => $this->bed->taskRepository()->delete($task));

        $page = $this->bed->get(TaskListQueryUseCase::class)->execute(
            accountId: $accountId,
            userId: $user->getId(),
            pagination: new PaginationModel(page: 1, perPage: 20),
        );

        $this->assertSame(0, $page->total);
        $this->assertSame([], $page->items);
    }
}
