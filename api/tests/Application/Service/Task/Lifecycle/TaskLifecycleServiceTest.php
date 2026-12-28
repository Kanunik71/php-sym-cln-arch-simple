<?php

declare(strict_types=1);

namespace App\Tests\Application\Service\Task\Lifecycle;

use App\Application\Enum\Task\TaskStatusEnum;
use App\Application\Event\Task\TaskCreatedEvent;
use App\Application\Event\TaskGroup\TaskGroupRecalculationByTaskRequestedEvent;
use App\Application\Service\Task\Lifecycle\TaskLifecycleService;
use App\Tests\DatabaseTestCase;
use App\Tests\Support\Trait\Common\AssertMessengerTrait;

final class TaskLifecycleServiceTest extends DatabaseTestCase
{
    use AssertMessengerTrait;

    public function testAfterTaskPersistedOnCreateDispatchesTaskCreatedEvent(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $service = $this->bed->get(TaskLifecycleService::class);
        $task = $this->bed->createTask($accountId, $user->getId(), 'Learn Symfony');

        $this->bed->run(function () use ($service, $task): void {
            $service->afterTaskPersisted(task: $task, created: true);
        });
        $this->bed->relayOutbox();

        $this->assertDispatched(
            TaskCreatedEvent::class,
            predicate: fn (TaskCreatedEvent $event): bool => $event->taskId === $task->getId()
                && $event->accountId === $accountId
                && $event->name === $task->getName()
                && $event->estimateTime === $task->getEstimateTime()
                && $event->parentId === $task->getParentId(),
        );
    }

    public function testAfterTaskPersistedOnUpdateRequestsRecalculation(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $task = $this->bed->createActiveTask($accountId, $user->getId(), 'Active task', 60);
        $service = $this->bed->get(TaskLifecycleService::class);

        $this->assertSame(TaskStatusEnum::Active, $this->bed->findTaskById($task->getId(), $accountId)?->getStatus());

        $finishedTask = $this->bed->createFinishedTask(
            accountId: $accountId,
            userId: $user->getId(),
            name: 'Active task',
            estimateTime: 60,
            id: $task->getId(),
        );

        $this->bed->run(function () use ($service, $finishedTask): void {
            $service->afterTaskPersisted(task: $finishedTask);
        });
        $this->bed->relayOutbox();

        $this->assertDispatched(
            TaskGroupRecalculationByTaskRequestedEvent::class,
            predicate: fn (TaskGroupRecalculationByTaskRequestedEvent $event): bool => $event->taskId === $task->getId()
                && $event->accountId === $accountId,
        );

        $this->assertSame(
            TaskStatusEnum::Finished,
            $this->bed->findTaskById($task->getId(), $accountId)->getStatus(),
        );
    }
}
