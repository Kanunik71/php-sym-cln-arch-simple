<?php

declare(strict_types=1);

namespace App\Tests\Application\UseCase\Task\Action;

use App\Application\Enum\Task\TaskStatusEnum;
use App\Application\Enum\Task\TaskUserStatusEnum;
use App\Application\Event\TaskGroup\TaskGroupRecalculationByTaskRequestedEvent;
use App\Application\Exception\FailureRoleEnum;
use App\Application\Exception\Task\InvalidTaskStatusTransitionException;
use App\Application\Exception\Task\TaskNotFoundException;
use App\Application\Exception\Task\UnauthorizedTaskAccessException;
use App\Application\Exception\User\UserNotFoundException;
use App\Application\Model\Task\Action\TaskChangeStatusModel;
use App\Application\UseCase\Task\Action\TaskChangeStatusUseCase;
use App\Tests\DatabaseTestCase;
use App\Tests\Support\Trait\Common\AssertMessengerTrait;
use App\Tests\Support\Trait\Model\AssertsTaskModelTrait;

final class TaskChangeStatusUseCaseTest extends DatabaseTestCase
{
    use AssertMessengerTrait;
    use AssertsTaskModelTrait;

    public function testActivateAndFinishTask(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $task = $this->bed->createTask($accountId, $user->getId(), 'Learn Symfony');
        $changeTaskStatus = $this->bed->get(TaskChangeStatusUseCase::class);

        $activate = new TaskChangeStatusModel(
            status: TaskStatusEnum::Active,
            assignUserId: $user->getId(),
            estimateTime: 120,
        );

        $active = $changeTaskStatus->execute(
            $activate,
            taskId: $task->getId(),
            userId: $user->getId(),
            accountId: $accountId,
        );

        $this->assertSame($activate->status, $active->status);
        $this->assertSame($activate->estimateTime, $active->estimateTime);
        $this->assertCount(1, $active->users);
        $this->assertSame($activate->assignUserId, $active->users[0]->userId);
        $this->assertSame(TaskUserStatusEnum::Active, $active->users[0]->status);
        $this->bed->relayOutbox();
        $this->assertDispatched(
            TaskGroupRecalculationByTaskRequestedEvent::class,
            predicate: fn (TaskGroupRecalculationByTaskRequestedEvent $event): bool => $event->taskId === $task->getId()
                && $event->accountId === $accountId,
        );

        $finish = new TaskChangeStatusModel(status: TaskStatusEnum::Finished);

        $finished = $changeTaskStatus->execute(
            $finish,
            taskId: $task->getId(),
            userId: $user->getId(),
            accountId: $accountId,
        );

        $this->assertSame($finish->status, $finished->status);
        $this->assertNotNull($finished->finishedDate);
        $this->bed->relayOutbox();
        $this->assertDispatched(
            TaskGroupRecalculationByTaskRequestedEvent::class,
            predicate: fn (TaskGroupRecalculationByTaskRequestedEvent $event): bool => $event->taskId === $task->getId()
                && $event->accountId === $accountId,
        );

        $this->bed->clear();
        $persisted = $this->bed->findTaskById($task->getId(), $accountId);
        $this->assertNotNull($persisted);
        $this->assertTaskModelMatches($persisted, $finished);
    }

    public function testInvalidStatusTransitionIsRejected(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $task = $this->bed->createTask($accountId, $user->getId(), 'Blocked transition');
        $changeTaskStatus = $this->bed->get(TaskChangeStatusUseCase::class);

        $this->expectException(InvalidTaskStatusTransitionException::class);

        $changeTaskStatus->execute(
            new TaskChangeStatusModel(status: TaskStatusEnum::Finished),
            taskId: $task->getId(),
            userId: $user->getId(),
            accountId: $accountId,
        );
    }

    public function testCannotChangeStatusOfAnotherUsersTask(): void
    {
        $owner = $this->bed->seedDefaultUser(email: 'owner@example.com');
        $accountId = $this->bed->createAccountFor($owner->getId());
        $task = $this->bed->createActiveTask($accountId, $owner->getId(), 'Owner task', 15);
        $other = $this->bed->createUser(email: 'other@example.com');
        $this->bed->addAccountMember($accountId, $other->getId());

        $changeTaskStatus = $this->bed->get(TaskChangeStatusUseCase::class);

        $this->expectException(UnauthorizedTaskAccessException::class);

        $changeTaskStatus->execute(
            new TaskChangeStatusModel(status: TaskStatusEnum::Canceled, cancelReason: 'Not mine'),
            taskId: $task->getId(),
            userId: $other->getId(),
            accountId: $accountId,
        );
    }

    public function testRejectsAssigneeWhoIsNotAccountMember(): void
    {
        $owner = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($owner->getId());
        $task = $this->bed->createTask($accountId, $owner->getId(), 'Open task');
        $outsider = $this->bed->createUser(email: 'outsider@example.com');

        try {
            $this->bed->get(TaskChangeStatusUseCase::class)->execute(
                new TaskChangeStatusModel(
                    status: TaskStatusEnum::Active,
                    assignUserId: $outsider->getId(),
                    estimateTime: 60,
                ),
                taskId: $task->getId(),
                userId: $owner->getId(),
                accountId: $accountId,
            );
            self::fail('Non-member assignee must be rejected.');
        } catch (UserNotFoundException $exception) {
            self::assertSame(FailureRoleEnum::UnprocessablePayload, $exception->getRole());
        }
    }

    public function testCancelingTaskOfAnotherAccountReturnsNotFound(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $otherAccountId = $this->bed->createAccountFor($user->getId(), 'Other account');
        $foreignTask = $this->bed->createActiveTask($otherAccountId, $user->getId(), 'Foreign task', 15);

        $this->expectException(TaskNotFoundException::class);

        $this->bed->get(TaskChangeStatusUseCase::class)->execute(
            new TaskChangeStatusModel(status: TaskStatusEnum::Finished),
            taskId: $foreignTask->getId(),
            userId: $user->getId(),
            accountId: $accountId,
        );
    }

    public function testCancelRequiresReasonAndSetsDates(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $task = $this->bed->createActiveTask($accountId, $user->getId(), 'Cancel me', 45);
        $changeTaskStatus = $this->bed->get(TaskChangeStatusUseCase::class);

        $cancel = new TaskChangeStatusModel(
            status: TaskStatusEnum::Canceled,
            cancelReason: 'Scope changed',
        );

        $result = $changeTaskStatus->execute(
            $cancel,
            taskId: $task->getId(),
            userId: $user->getId(),
            accountId: $accountId,
        );

        $this->assertSame($cancel->status, $result->status);
        $this->assertSame($cancel->cancelReason, $result->cancelReason);
        $this->assertNotNull($result->cancellationDate);
    }
}
