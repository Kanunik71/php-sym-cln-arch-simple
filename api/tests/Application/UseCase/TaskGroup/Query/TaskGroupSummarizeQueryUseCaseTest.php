<?php

declare(strict_types=1);

namespace App\Tests\Application\UseCase\TaskGroup\Query;

use App\Application\Model\TaskGroup\Action\TaskGroupCreateModel;
use App\Application\UseCase\TaskGroup\Action\TaskGroupAttachTaskUseCase;
use App\Application\UseCase\TaskGroup\Action\TaskGroupCreateUseCase;
use App\Application\UseCase\TaskGroup\Action\TaskGroupDeleteUseCase;
use App\Application\UseCase\TaskGroup\Action\TaskGroupRecalculationUseCase;
use App\Application\UseCase\TaskGroup\Action\TaskGroupRemoveTaskUseCase;
use App\Application\UseCase\TaskGroup\Query\TaskGroupSummarizeQueryUseCase;
use App\Shared\Utils\UidUtils;
use App\Tests\DatabaseTestCase;

final class TaskGroupSummarizeQueryUseCaseTest extends DatabaseTestCase
{
    public function testReturnsStatusCountsPerGroup(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());

        $initialTask = $this->bed->createTask($accountId, $user->getId(), 'Initial task');
        $activeTask = $this->bed->createActiveTask($accountId, $user->getId(), 'Active task');
        $finishedTask = $this->bed->createFinishedTask($accountId, $user->getId(), 'Finished task');
        $canceledTask = $this->bed->createCanceledTask($accountId, $user->getId(), 'No longer needed', 'Canceled task');

        $release = $this->bed->createTaskGroup($accountId, $user->getId(), 'Release 1.0');
        $this->bed->linkTaskGroupToTask($release, $initialTask->getId());
        $this->bed->linkTaskGroupToTask($release, $activeTask->getId());
        $this->bed->linkTaskGroupToTask($release, $finishedTask->getId());

        $empty = $this->bed->createTaskGroup($accountId, $user->getId(), 'Empty group');

        $backlog = $this->bed->createTaskGroup($accountId, $user->getId(), 'Backlog');
        $this->bed->linkTaskGroupToTask($backlog, $canceledTask->getId());

        $summarizeTaskGroups = $this->bed->get(TaskGroupSummarizeQueryUseCase::class);

        $summary = $summarizeTaskGroups->execute($accountId);

        $byId = [];
        foreach ($summary as $item) {
            $byId[$item->id] = $item;
        }

        $this->assertArrayHasKey($release->getId(), $byId);
        $this->assertSame('Release 1.0', $byId[$release->getId()]->name);
        $this->assertSame(1, $byId[$release->getId()]->taskStatusCounts->initial);
        $this->assertSame(1, $byId[$release->getId()]->taskStatusCounts->active);
        $this->assertSame(0, $byId[$release->getId()]->taskStatusCounts->canceled);
        $this->assertSame(1, $byId[$release->getId()]->taskStatusCounts->finished);

        $this->assertArrayHasKey($empty->getId(), $byId);
        $this->assertSame(0, $byId[$empty->getId()]->taskStatusCounts->initial);
        $this->assertSame(0, $byId[$empty->getId()]->taskStatusCounts->active);
        $this->assertSame(0, $byId[$empty->getId()]->taskStatusCounts->canceled);
        $this->assertSame(0, $byId[$empty->getId()]->taskStatusCounts->finished);

        $this->assertArrayHasKey($backlog->getId(), $byId);
        $this->assertSame(0, $byId[$backlog->getId()]->taskStatusCounts->initial);
        $this->assertSame(0, $byId[$backlog->getId()]->taskStatusCounts->active);
        $this->assertSame(1, $byId[$backlog->getId()]->taskStatusCounts->canceled);
        $this->assertSame(0, $byId[$backlog->getId()]->taskStatusCounts->finished);
    }

    public function testSummaryIsScopedToAccountAndIncludesAllOwners(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $otherAccountId = $this->bed->createAccountFor($user->getId(), 'Other account');
        $otherUser = $this->bed->createUser(email: 'other@example.com');
        $this->bed->addAccountMember($accountId, $otherUser->getId());

        $ownGroup = $this->bed->createTaskGroup($accountId, $user->getId(), 'Own group');
        $otherOwnerGroup = $this->bed->createTaskGroup($accountId, $otherUser->getId(), 'Other owner group');
        $foreignGroup = $this->bed->createTaskGroup($otherAccountId, $user->getId(), 'Foreign group');

        $summary = $this->bed->get(TaskGroupSummarizeQueryUseCase::class)->execute($accountId);
        $ids = array_map(static fn ($item): string => $item->id, $summary);

        $this->assertContains($ownGroup->getId(), $ids);
        $this->assertContains($otherOwnerGroup->getId(), $ids);
        $this->assertNotContains($foreignGroup->getId(), $ids);
    }

    public function testSoftDeletedTasksAreNotCounted(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $task = $this->bed->createActiveTask($accountId, $user->getId(), 'Deleted task');
        $group = $this->bed->createTaskGroupForTask($accountId, $task->getId(), $user->getId(), 'Release');
        $this->bed->run(fn () => $this->bed->taskRepository()->delete($task));

        $summary = $this->bed->get(TaskGroupSummarizeQueryUseCase::class)->execute($accountId);
        $byId = [];
        foreach ($summary as $item) {
            $byId[$item->id] = $item;
        }

        $this->assertArrayHasKey($group->getId(), $byId);
        $this->assertSame(0, $byId[$group->getId()]->taskStatusCounts->active);
    }

    public function testCacheDroppedAfterCreatingEmptyGroup(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $summarize = $this->bed->get(TaskGroupSummarizeQueryUseCase::class);
        self::assertCount(0, $summarize->execute($accountId));

        $group = $this->bed->get(TaskGroupCreateUseCase::class)->execute(
            new TaskGroupCreateModel(name: 'Empty group'),
            userId: $user->getId(),
            accountId: $accountId,
        );

        $summary = $summarize->execute($accountId);
        self::assertCount(1, $summary);
        foreach ($summary as $item) {
            self::assertSame($group->id, $item->id);
        }
    }

    public function testCacheDroppedAfterDeletingGroup(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $task = $this->bed->createTask($accountId, $user->getId(), 'Build feature');
        $group = $this->bed->createTaskGroupForTask($accountId, $task->getId(), $user->getId(), 'Release');
        $summarize = $this->bed->get(TaskGroupSummarizeQueryUseCase::class);
        self::assertCount(1, $summarize->execute($accountId));

        $this->bed->get(TaskGroupDeleteUseCase::class)->execute(
            userId: $user->getId(),
            taskId: $task->getId(),
            taskGroupId: $group->getId(),
            accountId: $accountId,
        );

        self::assertSame([], $summarize->execute($accountId));
    }

    public function testCacheDroppedAfterAttachingAndRemovingTask(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $finishedTask = $this->bed->createFinishedTask($accountId, $user->getId(), 'Finished task', 60);
        $activeTask = $this->bed->createActiveTask($accountId, $user->getId(), 'Active task', 30);
        $group = $this->bed->createTaskGroupForTask($accountId, $finishedTask->getId(), $user->getId(), 'Release');
        $summarize = $this->bed->get(TaskGroupSummarizeQueryUseCase::class);

        $before = $summarize->execute($accountId)[0];
        self::assertSame(1, $before->taskStatusCounts->finished);
        self::assertSame(0, $before->taskStatusCounts->active);

        $this->bed->get(TaskGroupAttachTaskUseCase::class)->execute(
            userId: $user->getId(),
            taskId: $activeTask->getId(),
            taskGroupId: $group->getId(),
            accountId: $accountId,
        );

        $attached = $summarize->execute($accountId)[0];
        self::assertSame(1, $attached->taskStatusCounts->finished);
        self::assertSame(1, $attached->taskStatusCounts->active);

        $this->bed->get(TaskGroupRemoveTaskUseCase::class)->execute(
            userId: $user->getId(),
            taskId: $finishedTask->getId(),
            taskGroupId: $group->getId(),
            removeTaskId: $activeTask->getId(),
            accountId: $accountId,
        );

        $detached = $summarize->execute($accountId)[0];
        self::assertSame(1, $detached->taskStatusCounts->finished);
        self::assertSame(0, $detached->taskStatusCounts->active);
    }

    public function testRecalculationInvalidatesCacheEvenWhenNoGroupsFound(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $summarize = $this->bed->get(TaskGroupSummarizeQueryUseCase::class);
        self::assertSame([], $summarize->execute($accountId));

        $this->bed->createTaskGroup($accountId, $user->getId(), 'Direct group');
        $this->bed->get(TaskGroupRecalculationUseCase::class)->recalculateByGroupIds([UidUtils::nil()], $accountId);

        self::assertCount(1, $summarize->execute($accountId));
    }
}
