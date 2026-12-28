<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Security;

use App\Infrastructure\Security\SecurityUser;
use LogicException;
use PHPUnit\Framework\TestCase;

final class SecurityUserTest extends TestCase
{
    public function testUserIdentifierIsUserIdAndNotEmail(): void
    {
        $user = new SecurityUser(
            id: '00000000-0000-7000-8000-000000000001',
            email: 'foo@example.com',
        );

        self::assertSame('00000000-0000-7000-8000-000000000001', $user->getUserIdentifier());
        self::assertSame('00000000-0000-7000-8000-000000000001', $user->getId());
        self::assertSame('foo@example.com', $user->getEmail());
        self::assertNull($user->getAccountId());
    }

    public function testAccountlessUserHasOnlyRoleUser(): void
    {
        $user = new SecurityUser(
            id: '00000000-0000-7000-8000-000000000001',
            email: 'foo@example.com',
            accountId: null,
        );

        self::assertSame(['ROLE_USER'], $user->getRoles());
    }

    public function testUserWithAccountHasRoleAccount(): void
    {
        $user = new SecurityUser(
            id: '00000000-0000-7000-8000-000000000001',
            email: 'foo@example.com',
            accountId: '00000000-0000-7000-8000-000000000002',
        );

        self::assertSame('00000000-0000-7000-8000-000000000002', $user->getAccountId());
        self::assertSame(['ROLE_USER', 'ROLE_ACCOUNT'], $user->getRoles());
    }

    public function testEmptyAccountIdIsTreatedAsAccountless(): void
    {
        $user = new SecurityUser(
            id: '00000000-0000-7000-8000-000000000001',
            email: 'foo@example.com',
            accountId: '',
        );

        self::assertSame(['ROLE_USER'], $user->getRoles());
    }

    public function testEmptyIdRejectsIdentifier(): void
    {
        $user = new SecurityUser(id: '', email: 'foo@example.com');

        $this->expectException(LogicException::class);

        $user->getUserIdentifier();
    }
}
