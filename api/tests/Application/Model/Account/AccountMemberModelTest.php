<?php

declare(strict_types=1);

namespace App\Tests\Application\Model\Account;

use App\Application\Enum\Account\AccountRoleEnum;
use App\Application\Model\Account\AccountMemberModel;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class AccountMemberModelTest extends TestCase
{
    public function testCreateBuildsMembership(): void
    {
        $member = AccountMemberModel::create('account-id', 'user-id', AccountRoleEnum::Admin);

        self::assertMatchesRegularExpression('/^[0-9a-fA-F-]{36}$/', $member->id);
        self::assertSame('account-id', $member->accountId);
        self::assertSame('user-id', $member->userId);
        self::assertSame(AccountRoleEnum::Admin, $member->role);
        self::assertInstanceOf(DateTimeImmutable::class, $member->createdAt);
    }
}
