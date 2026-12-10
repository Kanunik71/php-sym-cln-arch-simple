<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Persistence\Doctrine;

use App\Application\Model\Task\TaskModel;
use App\Application\Port\TransactionManagerInterface;
use App\Tests\DatabaseTestCase;
use RuntimeException;

final class DoctrineTransactionManagerTest extends DatabaseTestCase
{
    public function testCommitsAllWritesOfOneUnit(): void
    {
        $user = $this->bed->seedDefaultUser();
        $manager = $this->bed->get(TransactionManagerInterface::class);
        $tasks = $this->bed->taskRepository();
        $task = TaskModel::create(name: 'Mine', ownerId: $user->getId());

        $manager->run(
            function () use ($tasks, $task): void {
                $tasks->save($task, users: []);
            },
        );

        $this->bed->clear();
        self::assertNotNull($this->bed->findTaskById($task->getId()));
    }

    public function testRollsBackNestedWritesWhenTheOuterUnitFails(): void
    {
        $user = $this->bed->seedDefaultUser();
        $manager = $this->bed->get(TransactionManagerInterface::class);
        $tasks = $this->bed->taskRepository();
        $first = TaskModel::create(name: 'First', ownerId: $user->getId());
        $second = TaskModel::create(name: 'Second', ownerId: $user->getId());

        $caught = null;

        try {
            $manager->run(
                function () use ($manager, $tasks, $first, $second): void {
                    $tasks->save($first, users: []);

                    $manager->run(
                        function () use ($tasks, $second): void {
                            $tasks->save($second, users: []);
                        },
                    );

                    throw new RuntimeException('boom');
                },
            );
        } catch (RuntimeException $exception) {
            $caught = $exception;
        }

        self::assertSame('boom', $caught->getMessage());

        $this->bed->clear();
        self::assertNull($this->bed->findTaskById($first->getId()));
        self::assertNull($this->bed->findTaskById($second->getId()));
    }
}
