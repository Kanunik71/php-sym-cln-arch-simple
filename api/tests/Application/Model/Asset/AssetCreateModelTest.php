<?php

declare(strict_types=1);

namespace App\Tests\Application\Model\Asset;

use App\Application\Enum\Asset\AssetTypeEnum;
use App\Application\Exception\ValidationException;
use App\Application\Model\Asset\Action\AssetCreateModel;
use App\Application\ValueObject\Common\MoneyVo;
use App\Shared\Utils\UidUtils;
use PHPUnit\Framework\TestCase;

final class AssetCreateModelTest extends TestCase
{
    public function testAcceptsExactMaxLists(): void
    {
        $model = new AssetCreateModel(
            name: 'Laptop',
            price: new MoneyVo(999.99),
            type: AssetTypeEnum::Physical,
            taskIds: self::uniqueIds(AssetCreateModel::MAX_TASK_IDS),
            imageFileIds: self::uniqueIds(AssetCreateModel::MAX_IMAGE_FILE_IDS),
        );

        self::assertCount(AssetCreateModel::MAX_TASK_IDS, $model->taskIds);
        self::assertCount(AssetCreateModel::MAX_IMAGE_FILE_IDS, $model->imageFileIds);
    }

    public function testRejectsMoreThanMaxTaskIds(): void
    {
        $this->expectException(ValidationException::class);

        new AssetCreateModel(
            name: 'Laptop',
            price: new MoneyVo(999.99),
            type: AssetTypeEnum::Physical,
            taskIds: self::uniqueIds(AssetCreateModel::MAX_TASK_IDS + 1),
        );
    }

    public function testRejectsMoreThanMaxImageFileIds(): void
    {
        $this->expectException(ValidationException::class);

        new AssetCreateModel(
            name: 'Laptop',
            price: new MoneyVo(999.99),
            type: AssetTypeEnum::Physical,
            imageFileIds: self::uniqueIds(AssetCreateModel::MAX_IMAGE_FILE_IDS + 1),
        );
    }

    public function testDeduplicatesBeforeLimitCheck(): void
    {
        $taskIds = self::uniqueIds(AssetCreateModel::MAX_TASK_IDS);
        $taskIds[] = $taskIds[0];
        $imageFileIds = self::uniqueIds(AssetCreateModel::MAX_IMAGE_FILE_IDS);
        $imageFileIds[] = $imageFileIds[0];

        $model = new AssetCreateModel(
            name: 'Laptop',
            price: new MoneyVo(999.99),
            type: AssetTypeEnum::Physical,
            taskIds: $taskIds,
            imageFileIds: $imageFileIds,
        );

        self::assertCount(AssetCreateModel::MAX_TASK_IDS, $model->taskIds);
        self::assertCount(AssetCreateModel::MAX_IMAGE_FILE_IDS, $model->imageFileIds);
    }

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
