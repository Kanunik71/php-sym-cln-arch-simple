<?php

declare(strict_types=1);

namespace App\Tests\Application\Service\Task\Lifecycle;

use App\Application\Enum\Task\TaskUserStatusEnum;
use App\Application\Exception\FailureRoleEnum;
use App\Application\Exception\Task\TaskNotFoundException;
use App\Application\Exception\Task\UnauthorizedTaskAccessException;
use App\Application\Model\Task\TaskUserModel;
use App\Application\Service\Task\Lifecycle\TaskReferenceService;
use App\Shared\Utils\UidUtils;
use App\Tests\DatabaseTestCase;

final class TaskReferenceServiceTest extends DatabaseTestCase
{
    public function testAllowsAccessibleAndOpenTasks(): void
    {
        $owner = $this->bed->seedDefaultUser();
        $assigned = $this->bed->createTask(
            ownerId: $owner->getId(),
            name: 'Assigned task',
            users: [TaskUserModel::create($owner->getId(), TaskUserStatusEnum::Active)],
        );
        $open = $this->bed->createTask(ownerId: $owner->getId(), name: 'Open task');

        $this->bed->run(function () use ($owner, $assigned, $open): void {
            $this->bed->get(TaskReferenceService::class)->lockForUpdateAndAssertAccessible(
                [$assigned->getId(), $open->getId()],
                null,
                $owner->getId(),
            );
        });

        $this->addToAssertionCount(1);
    }

    public function testThrowsWhenTaskIsNotAccessible(): void
    {
        $owner = $this->bed->seedDefaultUser();
        $otherUser = $this->bed->createUser(email: 'other@example.com');
        $task = $this->bed->createTask(
            ownerId: $owner->getId(),
            name: 'Foreign task',
            users: [TaskUserModel::create($owner->getId(), TaskUserStatusEnum::Active)],
        );

        $this->expectException(UnauthorizedTaskAccessException::class);

        $this->bed->run(function () use ($task, $otherUser): void {
            $this->bed->get(TaskReferenceService::class)->lockForUpdateAndAssertAccessible(
                [$task->getId()],
                null,
                $otherUser->getId(),
            );
        });
    }

    public function testMissingRouteTaskIsResourceError(): void
    {
        $user = $this->bed->seedDefaultUser();
        $missingId = UidUtils::nil();

        try {
            $this->bed->run(function () use ($user, $missingId): void {
                $this->bed->get(TaskReferenceService::class)->lockForUpdateAndAssertAccessible(
                    [$missingId],
                    $missingId,
                    $user->getId(),
                );
            });
            self::fail('Missing route task must throw.');
        } catch (TaskNotFoundException $exception) {
            self::assertSame(FailureRoleEnum::TargetResourceMissing, $exception->getRole());
        }
    }

    public function testMissingPayloadTaskIsPayloadError(): void
    {
        $user = $this->bed->seedDefaultUser();
        $missingId = UidUtils::nil();

        try {
            $this->bed->run(function () use ($user, $missingId): void {
                $this->bed->get(TaskReferenceService::class)->lockForUpdateAndAssertAccessible(
                    [$missingId],
                    null,
                    $user->getId(),
                );
            });
            self::fail('Missing payload task must throw.');
        } catch (TaskNotFoundException $exception) {
            self::assertSame(FailureRoleEnum::UnprocessablePayload, $exception->getRole());
        }
    }
}
