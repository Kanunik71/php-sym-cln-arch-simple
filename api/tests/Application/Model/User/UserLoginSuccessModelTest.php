<?php

declare(strict_types=1);

namespace App\Tests\Application\Model\User;

use App\Application\Model\User\Read\UserLoginSuccessModel;
use PHPUnit\Framework\TestCase;

final class UserLoginSuccessModelTest extends TestCase
{
    public function testAllowsNullableAccountId(): void
    {
        $accountless = UserLoginSuccessModel::fromArray([
            'token' => 'jwt',
            'refreshToken' => 'rt',
            'accountId' => null,
        ]);
        $withAccount = UserLoginSuccessModel::fromArray([
            'token' => 'jwt',
            'refreshToken' => 'rt',
            'accountId' => '00000000-0000-7000-8000-000000000001',
        ]);

        self::assertNull($accountless->accountId);
        self::assertSame('Bearer', $accountless->tokenType);
        self::assertSame(900, $accountless->expiresIn);
        self::assertSame('00000000-0000-7000-8000-000000000001', $withAccount->accountId);
        self::assertNull($accountless->toArray()['accountId']);
    }
}
