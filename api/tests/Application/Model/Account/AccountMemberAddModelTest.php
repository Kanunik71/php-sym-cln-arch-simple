<?php

declare(strict_types=1);

namespace App\Tests\Application\Model\Account;

use App\Application\Enum\Account\AccountRoleEnum;
use App\Application\Model\Account\Action\AccountMemberAddModel;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class AccountMemberAddModelTest extends TestCase
{
    public function testDefaultsRoleToMember(): void
    {
        $model = AccountMemberAddModel::fromArray(['email' => 'member@example.com']);

        self::assertSame('member@example.com', $model->email->toString());
        self::assertSame(AccountRoleEnum::Member, $model->role);
        self::assertSame(
            ['email' => 'member@example.com', 'role' => 'member'],
            $model->toArray(),
        );
    }

    public function testParsesAdminRole(): void
    {
        $model = AccountMemberAddModel::fromArray([
            'email' => 'admin@example.com',
            'role' => 'admin',
        ]);

        self::assertSame(AccountRoleEnum::Admin, $model->role);
    }

    public function testRejectsOwnerRole(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Field "role" must be one of: admin, member.');

        AccountMemberAddModel::fromArray([
            'email' => 'owner@example.com',
            'role' => 'owner',
        ]);
    }

    public function testRejectsUnknownRole(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Field "role" must be one of: admin, member.');

        AccountMemberAddModel::fromArray([
            'email' => 'member@example.com',
            'role' => 'superadmin',
        ]);
    }

    public function testRejectsNonStringRole(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Field "role" must be a string.');

        AccountMemberAddModel::fromArray([
            'email' => 'member@example.com',
            'role' => 1,
        ]);
    }
}
