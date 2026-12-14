<?php

declare(strict_types=1);

namespace App\Tests\Support\Trait\TestBed;

use App\Application\Enum\TaskGroup\TaskGroupStatusEnum;
use App\Application\Model\TaskGroup\TaskGroupModel;
use App\Application\Port\TaskGroup\TaskGroupRepositoryInterface;
use App\Application\Service\TaskGroup\Lifecycle\TaskGroupRecalculationService;
use App\Shared\Utils\UidUtils;
use DateTimeImmutable;
use LogicException;

trait TaskGroupTestBedTrait
{
    public function taskGroupRepository(): TaskGroupRepositoryInterface
    {
        return $this->taskGroups;
    }

    public function createTaskGroup(
        string $ownerId,
        string $name = 'Task group',
        TaskGroupStatusEnum $status = TaskGroupStatusEnum::Initial,
        ?string $id = null,
        ?DateTimeImmutable $createdAt = null,
    ): TaskGroupModel {
        return $this->run(fn (): TaskGroupModel => $this->taskGroups->save(new TaskGroupModel(
            id: $id ?? UidUtils::generateString(),
            ownerId: $ownerId,
            name: $name,
            status: $status,
            createdAt: $createdAt ?? new DateTimeImmutable(),
        )));
    }

    public function createTaskGroupForTask(
        string $taskId,
        string $ownerId,
        string $name = 'Task group',
    ): TaskGroupModel {
        $task = $this->tasks->findById($taskId) ?? throw new LogicException(sprintf('Task "%s" not found.', $taskId));

        $taskGroup = $this->createTaskGroup(
            ownerId: $ownerId,
            name: $name,
            status: TaskGroupRecalculationService::statusFromMembership(1, $task->status->keepsAssetInProgress()),
        );

        $this->run(function () use ($taskGroup, $taskId): void {
            $this->taskGroupTaskLink()->attach($taskGroup->id, $taskId);
        });

        return $taskGroup;
    }

    public function linkTaskGroupToTask(TaskGroupModel $taskGroup, string $taskId): TaskGroupModel
    {
        $this->run(function () use ($taskGroup, $taskId): void {
            $this->taskGroupTaskLink()->attach($taskGroup->id, $taskId);
        });

        return $taskGroup;
    }

    public function findTaskGroupById(string $id): ?TaskGroupModel
    {
        return $this->taskGroups->findById($id);
    }
}
