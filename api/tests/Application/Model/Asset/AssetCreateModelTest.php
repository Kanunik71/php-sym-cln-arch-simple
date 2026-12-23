<?php

declare(strict_types=1);

namespace App\Tests\Application\Model\Asset;

use App\Application\Enum\Asset\AssetTypeEnum;
use App\Application\Model\Asset\Action\AssetCreateModel;
use App\Application\ValueObject\Common\MoneyVo;
use App\Shared\Utils\UidUtils;
use PHPUnit\Framework\TestCase;

final class AssetCreateModelTest extends TestCase
{
    public function testNormalizesDuplicateImageFileIdsKeepingFirstOccurrenceOrder(): void
    {
        $first = UidUtils::generateString();
        $second = UidUtils::generateString();

        $model = AssetCreateModel::fromArray([
            'name' => 'Laptop',
            'price' => 999.99,
            'type' => 'Physical',
            'imageFileIds' => [$first, $second, $first],
        ]);

        self::assertSame([$first, $second], $model->imageFileIds);
    }

    public function testNormalizesDuplicateTaskIds(): void
    {
        $taskId = UidUtils::generateString();

        $model = AssetCreateModel::fromArray([
            'name' => 'Laptop',
            'price' => 999.99,
            'type' => 'Physical',
            'taskIds' => [$taskId, $taskId],
        ]);

        self::assertSame([$taskId], $model->taskIds);
    }

    public function testConstructorNormalizesDuplicateIds(): void
    {
        $fileId = UidUtils::generateString();
        $taskId = UidUtils::generateString();

        $model = new AssetCreateModel(
            name: 'Laptop',
            price: new MoneyVo(999.99),
            type: AssetTypeEnum::Physical,
            taskIds: [$taskId, $taskId],
            imageFileIds: [$fileId, $fileId],
        );

        self::assertSame([$taskId], $model->taskIds);
        self::assertSame([$fileId], $model->imageFileIds);
    }
}
