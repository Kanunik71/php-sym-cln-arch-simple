<?php

declare(strict_types=1);

namespace App\Tests\Application\UseCase\TaskGroup\Action;

use App\Application\Cache\TaskGroup\TaskGroupSummaryCache;
use App\Application\Enum\TaskGroup\TaskGroupStatusEnum;
use App\Application\Port\Transaction\TransactionManagerInterface;
use App\Application\UseCase\TaskGroup\Action\TaskGroupRecalculationUseCase;
use App\Tests\DatabaseTestCase;

final class TaskGroupRecalculationUseCaseTest extends DatabaseTestCase
{
    public function testRecalculateByTaskIdPersistsCompletedStatus(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $task = $this->bed->createFinishedTask($accountId, $user->getId(), 'Build feature', 60);
        $taskGroup = $this->bed->createTaskGroup(
            $accountId,
            $user->getId(),
            'Release',
            TaskGroupStatusEnum::InProgress,
        );
        $this->bed->linkTaskGroupToTask($taskGroup, $task->getId());

        $useCase = $this->bed->get(TaskGroupRecalculationUseCase::class);
        $useCase->recalculateByTaskId($task->getId(), $accountId);

        $this->bed->clear();
        $persisted = $this->bed->findTaskGroupById($taskGroup->getId(), $accountId);
        $this->assertNotNull($persisted);
        $this->assertSame(TaskGroupStatusEnum::Completed, $persisted->getStatus());
    }

    public function testRecalculateSkipsSaveWhenStatusUnchanged(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $task = $this->bed->createActiveTask($accountId, $user->getId(), 'Active task', 60);
        $taskGroup = $this->bed->createTaskGroup(
            $accountId,
            $user->getId(),
            'Release',
            TaskGroupStatusEnum::InProgress,
        );
        $this->bed->linkTaskGroupToTask($taskGroup, $task->getId());

        $useCase = $this->bed->get(TaskGroupRecalculationUseCase::class);
        $useCase->recalculateByTaskId($task->getId(), $accountId);

        $this->bed->clear();
        $persisted = $this->bed->findTaskGroupById($taskGroup->getId(), $accountId);
        $this->assertNotNull($persisted);
        $this->assertSame(TaskGroupStatusEnum::InProgress, $persisted->getStatus());
    }

    public function testRecalculateByGroupIdsLoadsGroupsInBatches(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());

        $taskA = $this->bed->createFinishedTask($accountId, $user->getId(), 'Task A', 60);
        $taskB = $this->bed->createFinishedTask($accountId, $user->getId(), 'Task B', 60);
        $taskC = $this->bed->createFinishedTask($accountId, $user->getId(), 'Task C', 60);

        $groupA = $this->bed->createTaskGroup($accountId, $user->getId(), 'A', TaskGroupStatusEnum::InProgress);
        $groupB = $this->bed->createTaskGroup($accountId, $user->getId(), 'B', TaskGroupStatusEnum::InProgress);
        $groupC = $this->bed->createTaskGroup($accountId, $user->getId(), 'C', TaskGroupStatusEnum::InProgress);
        $this->bed->linkTaskGroupToTask($groupA, $taskA->getId());
        $this->bed->linkTaskGroupToTask($groupB, $taskB->getId());
        $this->bed->linkTaskGroupToTask($groupC, $taskC->getId());

        $useCase = new TaskGroupRecalculationUseCase(
            $this->bed->taskGroupRepository(),
            $this->bed->get(TaskGroupSummaryCache::class),
            $this->bed->get(TransactionManagerInterface::class),
            batchSize: 2,
        );
        $useCase->recalculateByGroupIds(
            [
                $groupA->getId(),
                $groupB->getId(),
                $groupC->getId(),
            ],
            $accountId,
        );

        $this->bed->clear();
        $this->assertSame(TaskGroupStatusEnum::Completed, $this->bed->findTaskGroupById($groupA->getId(), $accountId)?->getStatus());
        $this->assertSame(TaskGroupStatusEnum::Completed, $this->bed->findTaskGroupById($groupB->getId(), $accountId)?->getStatus());
        $this->assertSame(TaskGroupStatusEnum::Completed, $this->bed->findTaskGroupById($groupC->getId(), $accountId)?->getStatus());
    }

    public function testRecalculateIgnoresGroupsOfAnotherAccount(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $otherAccountId = $this->bed->createAccountFor($user->getId(), 'Other account');
        $task = $this->bed->createFinishedTask($otherAccountId, $user->getId(), 'Foreign task', 60);
        $group = $this->bed->createTaskGroup(
            $otherAccountId,
            $user->getId(),
            'Foreign group',
            TaskGroupStatusEnum::InProgress,
        );
        $this->bed->linkTaskGroupToTask($group, $task->getId());

        $this->bed->get(TaskGroupRecalculationUseCase::class)->recalculateByGroupIds([$group->getId()], $accountId);

        $this->bed->clear();
        $this->assertSame(
            TaskGroupStatusEnum::InProgress,
            $this->bed->findTaskGroupById($group->getId(), $otherAccountId)?->getStatus(),
        );
    }
}
