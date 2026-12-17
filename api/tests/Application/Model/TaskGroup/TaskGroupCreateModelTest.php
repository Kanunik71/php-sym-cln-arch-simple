<?php

declare(strict_types=1);

namespace App\Tests\Application\Model\TaskGroup;

use App\Application\Model\TaskGroup\Action\TaskGroupCreateModel;
use App\Shared\Utils\UidUtils;
use PHPUnit\Framework\TestCase;

final class TaskGroupCreateModelTest extends TestCase
{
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
}
