<?php

declare(strict_types=1);

namespace App\Tests\Application\Model\Asset;

use App\Application\Model\Asset\Action\AssetUpdateModel;
use App\Shared\Utils\UidUtils;
use PHPUnit\Framework\TestCase;

final class AssetUpdateModelTest extends TestCase
{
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
}
