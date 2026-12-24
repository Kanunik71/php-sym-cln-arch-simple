<?php

declare(strict_types=1);

namespace App\Tests\Application\Model\TaskGroup;

use App\Application\Exception\ValidationException;
use App\Application\Model\TaskGroup\Action\TaskGroupCreateModel;
use App\Shared\Utils\UidUtils;
use PHPUnit\Framework\TestCase;

final class TaskGroupCreateModelTest extends TestCase
{
    public function testAcceptsExactMaxTaskIds(): void
    {
        $model = new TaskGroupCreateModel(
            name: 'Sprint',
            taskIds: self::uniqueIds(TaskGroupCreateModel::MAX_TASK_IDS),
        );

        self::assertCount(TaskGroupCreateModel::MAX_TASK_IDS, $model->taskIds);
    }

    public function testRejectsMoreThanMaxTaskIds(): void
    {
        $this->expectException(ValidationException::class);

        new TaskGroupCreateModel(
            name: 'Sprint',
            taskIds: self::uniqueIds(TaskGroupCreateModel::MAX_TASK_IDS + 1),
        );
    }

    public function testDeduplicatesBeforeLimitCheck(): void
    {
        $taskIds = self::uniqueIds(TaskGroupCreateModel::MAX_TASK_IDS);
        $taskIds[] = $taskIds[0];

        $model = new TaskGroupCreateModel(name: 'Sprint', taskIds: $taskIds);

        self::assertCount(TaskGroupCreateModel::MAX_TASK_IDS, $model->taskIds);
    }

    public function testNormalizesDuplicateTaskIds(): void
    {
        $first = UidUtils::generateString();
        $second = UidUtils::generateString();

        $model = TaskGroupCreateModel::fromArray([
            'name' => 'Sprint',
            'taskIds' => [$first, $second, $first],
        ]);

        self::assertSame([$first, $second], $model->taskIds);
    }

    /** @return list<string> */
    private static function uniqueIds(int $count): array
    {
        $ids = [];
        for ($i = 0; $i < $count; ++$i) {
            $ids[] = UidUtils::generateString();
        }

        return $ids;
    }
}
