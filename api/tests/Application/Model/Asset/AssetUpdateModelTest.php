<?php

declare(strict_types=1);

namespace App\Tests\Application\Model\Asset;

use App\Application\Exception\ValidationException;
use App\Application\Model\Asset\Action\AssetUpdateModel;
use App\Application\ValueObject\Common\MoneyVo;
use App\Shared\Utils\UidUtils;
use PHPUnit\Framework\TestCase;

final class AssetUpdateModelTest extends TestCase
{
    public function testAcceptsExactMaxImageFileIds(): void
    {
        $model = new AssetUpdateModel(
            name: 'Laptop',
            price: new MoneyVo(999.99),
            imageFileIds: self::uniqueIds(AssetUpdateModel::MAX_IMAGE_FILE_IDS),
        );

        self::assertCount(AssetUpdateModel::MAX_IMAGE_FILE_IDS, $model->imageFileIds);
    }

    public function testRejectsMoreThanMaxImageFileIds(): void
    {
        $this->expectException(ValidationException::class);

        new AssetUpdateModel(
            name: 'Laptop',
            price: new MoneyVo(999.99),
            imageFileIds: self::uniqueIds(AssetUpdateModel::MAX_IMAGE_FILE_IDS + 1),
        );
    }

    public function testDeduplicatesBeforeLimitCheck(): void
    {
        $imageFileIds = self::uniqueIds(AssetUpdateModel::MAX_IMAGE_FILE_IDS);
        $imageFileIds[] = $imageFileIds[0];

        $model = new AssetUpdateModel(
            name: 'Laptop',
            price: new MoneyVo(999.99),
            imageFileIds: $imageFileIds,
        );

        self::assertCount(AssetUpdateModel::MAX_IMAGE_FILE_IDS, $model->imageFileIds);
    }

    public function testNormalizesDuplicateImageFileIdsKeepingFirstOccurrenceOrder(): void
    {
        $first = UidUtils::generateString();
        $second = UidUtils::generateString();

        $model = AssetUpdateModel::fromArray([
            'name' => 'Laptop',
            'price' => 999.99,
            'imageFileIds' => [$first, $second, $first],
        ]);

        self::assertSame([$first, $second], $model->imageFileIds);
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
