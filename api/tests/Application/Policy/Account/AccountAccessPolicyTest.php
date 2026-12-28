<?php

declare(strict_types=1);

namespace App\Tests\Application\Policy\Account;

use App\Application\Enum\Account\AccountRoleEnum;
use App\Application\Policy\Account\AccountAccessPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AccountAccessPolicyTest extends TestCase
{
    public function testOnlyOwnerAndAdminManageMembers(): void
    {
        $policy = new AccountAccessPolicy();

        self::assertTrue($policy->canManageMembers(AccountRoleEnum::Owner));
        self::assertTrue($policy->canManageMembers(AccountRoleEnum::Admin));
        self::assertFalse($policy->canManageMembers(AccountRoleEnum::Member));
    }

    public function testOnlyOwnerUpdatesAndDeletesAccount(): void
    {
        $policy = new AccountAccessPolicy();

        self::assertTrue($policy->canUpdate(AccountRoleEnum::Owner));
        self::assertTrue($policy->canDelete(AccountRoleEnum::Owner));
        self::assertFalse($policy->canUpdate(AccountRoleEnum::Admin));
        self::assertFalse($policy->canUpdate(AccountRoleEnum::Member));
        self::assertFalse($policy->canDelete(AccountRoleEnum::Admin));
        self::assertFalse($policy->canDelete(AccountRoleEnum::Member));
    }

    /**
     * @return iterable<string, array{AccountRoleEnum, AccountRoleEnum, bool}>
     */
    public static function removeMatrix(): iterable
    {
        yield 'owner removes member' => [AccountRoleEnum::Owner, AccountRoleEnum::Member, true];
        yield 'owner removes admin' => [AccountRoleEnum::Owner, AccountRoleEnum::Admin, true];
        yield 'owner removes owner' => [AccountRoleEnum::Owner, AccountRoleEnum::Owner, false];
        yield 'admin removes member' => [AccountRoleEnum::Admin, AccountRoleEnum::Member, true];
        yield 'admin removes admin' => [AccountRoleEnum::Admin, AccountRoleEnum::Admin, true];
        yield 'admin removes owner' => [AccountRoleEnum::Admin, AccountRoleEnum::Owner, false];
        yield 'member removes member' => [AccountRoleEnum::Member, AccountRoleEnum::Member, false];
        yield 'member removes admin' => [AccountRoleEnum::Member, AccountRoleEnum::Admin, false];
        yield 'member removes owner' => [AccountRoleEnum::Member, AccountRoleEnum::Owner, false];
    }

    #[DataProvider('removeMatrix')]
    public function testCanRemoveMember(
        AccountRoleEnum $actorRole,
        AccountRoleEnum $targetRole,
        bool $expected,
    ): void {
        $policy = new AccountAccessPolicy();

        self::assertSame($expected, $policy->canRemoveMember($actorRole, $targetRole));
    }
}
