<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Security;

use App\Infrastructure\Security\DoctrineUserProvider;
use App\Infrastructure\Security\SecurityUser;
use App\Shared\Utils\UidUtils;
use App\Tests\DatabaseTestCase;
use stdClass;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;

final class DoctrineUserProviderTest extends DatabaseTestCase
{
    public function testLoadUserByIdentifierResolvesValidLastAccount(): void
    {
        $user = $this->bed->createUser(email: 'provider@example.com');
        $accountId = $this->bed->createOwnedAccount($user);
        $provider = $this->bed->get(DoctrineUserProvider::class);

        $securityUser = $provider->loadUserByIdentifier($user->getId());

        self::assertInstanceOf(SecurityUser::class, $securityUser);
        self::assertSame($user->getId(), $securityUser->getId());
        self::assertSame($accountId, $securityUser->getAccountId());
        self::assertSame(['ROLE_USER', 'ROLE_ACCOUNT'], $securityUser->getRoles());
    }

    public function testLoadUserByIdentifierDropsInvalidLastAccount(): void
    {
        $user = $this->bed->createUser(email: 'stale-provider@example.com');
        $accountId = $this->bed->createOwnedAccount($user);
        $account = $this->bed->accountRepository()->findById($accountId);
        self::assertNotNull($account);
        $this->bed->run(fn () => $this->bed->accountRepository()->softDelete($account));
        $provider = $this->bed->get(DoctrineUserProvider::class);

        $securityUser = $provider->loadUserByIdentifier($user->getId());

        self::assertInstanceOf(SecurityUser::class, $securityUser);
        self::assertNull($securityUser->getAccountId());
        self::assertSame(['ROLE_USER'], $securityUser->getRoles());
    }

    public function testLoadUserByIdentifierThrowsWhenUserMissing(): void
    {
        $provider = $this->bed->get(DoctrineUserProvider::class);

        $this->expectException(UserNotFoundException::class);

        $provider->loadUserByIdentifier(UidUtils::nil());
    }

    public function testPayloadNullAccountIdReturnsAccountlessUser(): void
    {
        $user = $this->bed->createUser(email: 'payload-null@example.com');
        $this->bed->createOwnedAccount($user);
        $provider = $this->bed->get(DoctrineUserProvider::class);

        $securityUser = $provider->loadUserByIdentifierAndPayload($user->getId(), ['accountId' => null]);

        self::assertInstanceOf(SecurityUser::class, $securityUser);
        self::assertNull($securityUser->getAccountId());
        self::assertSame(['ROLE_USER'], $securityUser->getRoles());
    }

    public function testPayloadWithValidAccountReturnsAccountUser(): void
    {
        $user = $this->bed->createUser(email: 'payload-account@example.com');
        $accountId = $this->bed->createOwnedAccount($user);
        $provider = $this->bed->get(DoctrineUserProvider::class);

        $securityUser = $provider->loadUserByIdentifierAndPayload($user->getId(), ['accountId' => $accountId]);

        self::assertInstanceOf(SecurityUser::class, $securityUser);
        self::assertSame($accountId, $securityUser->getAccountId());
        self::assertSame(['ROLE_USER', 'ROLE_ACCOUNT'], $securityUser->getRoles());
    }

    public function testPayloadWithUppercaseAccountIdReturnsCanonicalAccountUser(): void
    {
        $user = $this->bed->createUser(email: 'payload-uppercase@example.com');
        $accountId = $this->bed->createOwnedAccount($user);
        $provider = $this->bed->get(DoctrineUserProvider::class);

        $securityUser = $provider->loadUserByIdentifierAndPayload(
            $user->getId(),
            ['accountId' => strtoupper($accountId)],
        );

        self::assertInstanceOf(SecurityUser::class, $securityUser);
        self::assertSame($accountId, $securityUser->getAccountId());
        self::assertSame(['ROLE_USER', 'ROLE_ACCOUNT'], $securityUser->getRoles());
    }

    public function testPayloadWithWrongLastAccountIdIsRejected(): void
    {
        $user = $this->bed->createUser(email: 'payload-stale@example.com');
        $this->bed->createOwnedAccount($user);
        $otherAccountId = $this->bed->createAccountFor($user->getId(), 'Other');
        $provider = $this->bed->get(DoctrineUserProvider::class);

        $this->expectException(BadCredentialsException::class);

        $provider->loadUserByIdentifierAndPayload($user->getId(), ['accountId' => $otherAccountId]);
    }

    public function testPayloadWithNonMemberAccountIsRejected(): void
    {
        $user = $this->bed->createUser(email: 'payload-foreign@example.com');
        $this->bed->createOwnedAccount($user);
        $other = $this->bed->createUser(email: 'other-provider@example.com');
        $foreignAccountId = $this->bed->createOwnedAccount($other);
        $provider = $this->bed->get(DoctrineUserProvider::class);

        $this->expectException(BadCredentialsException::class);

        $provider->loadUserByIdentifierAndPayload($user->getId(), ['accountId' => $foreignAccountId]);
    }

    public function testPayloadWithDeletedAccountIsRejected(): void
    {
        $user = $this->bed->createUser(email: 'payload-deleted@example.com');
        $accountId = $this->bed->createOwnedAccount($user);
        $account = $this->bed->accountRepository()->findById($accountId);
        self::assertNotNull($account);
        $this->bed->run(fn () => $this->bed->accountRepository()->softDelete($account));
        $provider = $this->bed->get(DoctrineUserProvider::class);

        $this->expectException(BadCredentialsException::class);

        $provider->loadUserByIdentifierAndPayload($user->getId(), ['accountId' => $accountId]);
    }

    public function testPayloadWithMalformedAccountIdIsRejected(): void
    {
        $user = $this->bed->createUser(email: 'payload-malformed@example.com');
        $this->bed->createOwnedAccount($user);
        $provider = $this->bed->get(DoctrineUserProvider::class);

        $this->expectException(BadCredentialsException::class);

        $provider->loadUserByIdentifierAndPayload($user->getId(), ['accountId' => 'not-a-uuid']);
    }

    public function testPayloadWithNonStringAccountIdIsRejected(): void
    {
        $user = $this->bed->createUser(email: 'payload-type@example.com');
        $this->bed->createOwnedAccount($user);
        $provider = $this->bed->get(DoctrineUserProvider::class);

        $this->expectException(BadCredentialsException::class);

        $provider->loadUserByIdentifierAndPayload($user->getId(), ['accountId' => 123]);
    }

    public function testPayloadForSoftDeletedUserIsRejected(): void
    {
        $user = $this->bed->createUser(email: 'payload-deleted-user@example.com');
        $accountId = $this->bed->createOwnedAccount($user);
        $this->bed->run(fn () => $this->bed->userRepository()->delete($user));
        $provider = $this->bed->get(DoctrineUserProvider::class);

        $this->expectException(UserNotFoundException::class);

        $provider->loadUserByIdentifierAndPayload($user->getId(), ['accountId' => $accountId]);
    }

    public function testRefreshUserReloadsFromDatabase(): void
    {
        $user = $this->bed->createUser(email: 'refresh-provider@example.com');
        $accountId = $this->bed->createOwnedAccount($user);
        $provider = $this->bed->get(DoctrineUserProvider::class);
        $stale = new SecurityUser($user->getId(), 'refresh-provider@example.com', null);

        $refreshed = $provider->refreshUser($stale);

        self::assertInstanceOf(SecurityUser::class, $refreshed);
        self::assertSame($accountId, $refreshed->getAccountId());
        self::assertTrue($provider->supportsClass(SecurityUser::class));
        self::assertFalse($provider->supportsClass(stdClass::class));
    }
}
