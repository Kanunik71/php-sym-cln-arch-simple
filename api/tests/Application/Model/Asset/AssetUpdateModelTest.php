<?php

declare(strict_types=1);

namespace App\Tests\Application\Model\Asset;

use App\Application\Model\Asset\Action\AssetUpdateModel;
use App\Shared\Utils\UidUtils;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class AssetUpdateModelTest extends TestCase
{
    public function testRejectsDuplicateImageFileIds(): void
    {
        $fileId = UidUtils::generateString();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Field "imageFileIds" must not contain duplicates.');

        AssetUpdateModel::fromArray([
            'name' => 'Laptop',
            'price' => 999.99,
            'imageFileIds' => [$fileId, $fileId],
        ]);
    }
}
