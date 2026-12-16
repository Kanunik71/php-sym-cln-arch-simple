<?php

declare(strict_types=1);

namespace App\Tests\Application\Model\Asset;

use App\Application\Model\Asset\Action\AssetCreateModel;
use App\Shared\Utils\UidUtils;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class AssetCreateModelTest extends TestCase
{
    public function testRejectsDuplicateImageFileIds(): void
    {
        $fileId = UidUtils::generateString();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Field "imageFileIds" must not contain duplicates.');

        AssetCreateModel::fromArray([
            'name' => 'Laptop',
            'price' => 999.99,
            'type' => 'Physical',
            'imageFileIds' => [$fileId, $fileId],
        ]);
    }

    public function testAllowsDuplicateTaskIds(): void
    {
        $taskId = UidUtils::generateString();

        $model = AssetCreateModel::fromArray([
            'name' => 'Laptop',
            'price' => 999.99,
            'type' => 'Physical',
            'taskIds' => [$taskId, $taskId],
        ]);

        self::assertSame([$taskId, $taskId], $model->taskIds);
    }
}
