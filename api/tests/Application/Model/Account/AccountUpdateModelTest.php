<?php

declare(strict_types=1);

namespace App\Tests\Application\Model\Account;

use App\Application\Exception\ValidationException;
use App\Application\Model\Account\Action\AccountUpdateModel;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class AccountUpdateModelTest extends TestCase
{
    public function testParsesName(): void
    {
        $model = AccountUpdateModel::fromArray(['name' => '  Renamed  ']);

        self::assertSame('Renamed', $model->name->toString());
        self::assertSame(['name' => 'Renamed'], $model->toArray());
    }

    public function testRejectsMissingOrNonStringName(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Field "name" is required.');

        AccountUpdateModel::fromArray([]);
    }

    public function testRejectsNameTooLong(): void
    {
        $this->expectException(ValidationException::class);

        AccountUpdateModel::fromArray(['name' => str_repeat('a', 256)]);
    }
}
