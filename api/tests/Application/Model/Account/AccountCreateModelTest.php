<?php

declare(strict_types=1);

namespace App\Tests\Application\Model\Account;

use App\Application\Exception\ValidationException;
use App\Application\Model\Account\Action\AccountCreateModel;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class AccountCreateModelTest extends TestCase
{
    public function testParsesName(): void
    {
        $model = AccountCreateModel::fromArray(['name' => '  Demo  ']);

        self::assertSame('Demo', $model->name->toString());
        self::assertSame(['name' => 'Demo'], $model->toArray());
    }

    public function testRejectsMissingOrNonStringName(): void
    {
        foreach ([[], ['name' => 123], ['name' => null]] as $payload) {
            try {
                AccountCreateModel::fromArray($payload);
                self::fail('Expected InvalidArgumentException.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Field "name" is required.', $exception->getMessage());
            }
        }
    }

    public function testRejectsBlankName(): void
    {
        $this->expectException(ValidationException::class);

        AccountCreateModel::fromArray(['name' => '   ']);
    }
}
