<?php

declare(strict_types=1);

namespace App\Tests\Application\Model\User;

use App\Application\Model\User\Action\UserLoginModel;
use App\Application\ValueObject\Common\EmailVo;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class UserLoginModelTest extends TestCase
{
    public function testAccountIdIsOptional(): void
    {
        $model = UserLoginModel::fromArray([
            'email' => 'john@example.com',
            'password' => 'secret123',
        ]);

        self::assertNull($model->accountId);
        self::assertNull($model->toArray()['accountId']);
    }

    public function testParsesAccountId(): void
    {
        $accountId = '00000000-0000-7000-8000-000000000001';

        $model = UserLoginModel::fromArray([
            'email' => 'john@example.com',
            'password' => 'secret123',
            'accountId' => $accountId,
        ]);

        self::assertSame($accountId, $model->accountId);
        self::assertSame($accountId, $model->toArray()['accountId']);
    }

    public function testRejectsInvalidAccountId(): void
    {
        foreach (['not-a-uuid', 123, ''] as $accountId) {
            try {
                UserLoginModel::fromArray([
                    'email' => 'john@example.com',
                    'password' => 'secret123',
                    'accountId' => $accountId,
                ]);
                self::fail('Expected InvalidArgumentException.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Field "accountId" must be a valid UUID.', $exception->getMessage());
            }
        }
    }

    public function testConstructorAcceptsEmailValueObject(): void
    {
        $model = new UserLoginModel(
            email: new EmailVo('John@Example.com'),
            password: 'secret123',
            accountId: null,
        );

        self::assertSame('john@example.com', $model->email->toString());
    }
}
