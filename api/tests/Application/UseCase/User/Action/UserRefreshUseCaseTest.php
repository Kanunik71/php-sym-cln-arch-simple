<?php

declare(strict_types=1);

namespace App\Tests\Application\UseCase\User\Action;

use App\Application\Exception\Auth\InvalidRefreshTokenException;
use App\Application\Model\Auth\RefreshTokenModel;
use App\Application\Model\User\Action\UserRefreshModel;
use App\Application\Service\Auth\RefreshTokenService;
use App\Application\UseCase\User\Action\UserRefreshUseCase;
use App\Shared\Utils\UidUtils;
use App\Tests\DatabaseTestCase;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;

final class UserRefreshUseCaseTest extends DatabaseTestCase
{
    public function testRotatesAccountlessToken(): void
    {
        $user = $this->bed->createUser(email: 'accountless-refresh@example.com');
        $created = $this->bed->run(
            fn () => $this->bed->get(RefreshTokenService::class)->create($user->getId(), null),
        );

        $result = $this->bed->get(UserRefreshUseCase::class)->execute(
            new UserRefreshModel(refreshToken: $created->token),
        );

        self::assertNull($result->accountId);
        self::assertNotSame('', $result->token);
        self::assertNotSame($created->token, $result->refreshToken);
    }

    public function testRotatesAccountToken(): void
    {
        $user = $this->bed->createUser(email: 'account-refresh@example.com');
        $accountId = $this->bed->createOwnedAccount($user, 'Account');
        $created = $this->bed->run(
            fn () => $this->bed->get(RefreshTokenService::class)->create($user->getId(), $accountId),
        );

        $result = $this->bed->get(UserRefreshUseCase::class)->execute(
            new UserRefreshModel(refreshToken: $created->token),
        );

        self::assertSame($accountId, $result->accountId);
        $this->bed->clear();
        $stored = $this->bed->refreshTokenRepository()
            ->findByHash(RefreshTokenService::hash($result->refreshToken));
        self::assertNotNull($stored);
        self::assertSame($accountId, $stored->accountId);
    }

    public function testRejectsAndRevokesFamilyWhenAccountSwitchChangedLastAccountId(): void
    {
        $user = $this->bed->createUser(email: 'stale-refresh@example.com');
        $accountA = $this->bed->createOwnedAccount($user, 'A');
        $accountB = $this->bed->createAccountFor($user->getId(), 'B');
        $created = $this->bed->run(
            fn () => $this->bed->get(RefreshTokenService::class)->create($user->getId(), $accountA),
        );
        $this->bed->run(fn () => $this->bed->userRepository()->updateLastAccountId($user->getId(), $accountB));

        $this->expectException(InvalidRefreshTokenException::class);

        try {
            $this->bed->get(UserRefreshUseCase::class)->execute(
                new UserRefreshModel(refreshToken: $created->token),
            );
        } finally {
            $this->bed->clear();
            $stored = $this->bed->refreshTokenRepository()
                ->findByHash(RefreshTokenService::hash($created->token));
            self::assertNotNull($stored);
            self::assertTrue($stored->isRevoked());
        }
    }

    public function testRejectsAndRevokesFamilyWhenMembershipRemoved(): void
    {
        $user = $this->bed->createUser(email: 'removed-member@example.com');
        $accountId = $this->bed->createOwnedAccount($user, 'Account');
        $created = $this->bed->run(
            fn () => $this->bed->get(RefreshTokenService::class)->create($user->getId(), $accountId),
        );
        $this->bed->run(fn () => $this->bed->accountRepository()->removeMember($accountId, $user->getId()));

        $this->expectException(InvalidRefreshTokenException::class);

        try {
            $this->bed->get(UserRefreshUseCase::class)->execute(
                new UserRefreshModel(refreshToken: $created->token),
            );
        } finally {
            $this->bed->clear();
            $stored = $this->bed->refreshTokenRepository()
                ->findByHash(RefreshTokenService::hash($created->token));
            self::assertNotNull($stored);
            self::assertTrue($stored->isRevoked());
        }
    }

    public function testRejectsAndRevokesFamilyWhenAccountDeleted(): void
    {
        $user = $this->bed->createUser(email: 'deleted-account@example.com');
        $accountId = $this->bed->createOwnedAccount($user, 'Account');
        $created = $this->bed->run(
            fn () => $this->bed->get(RefreshTokenService::class)->create($user->getId(), $accountId),
        );
        $account = $this->bed->accountRepository()->findById($accountId);
        self::assertNotNull($account);
        $this->bed->run(fn () => $this->bed->accountRepository()->softDelete($account));

        $this->expectException(InvalidRefreshTokenException::class);

        try {
            $this->bed->get(UserRefreshUseCase::class)->execute(
                new UserRefreshModel(refreshToken: $created->token),
            );
        } finally {
            $this->bed->clear();
            $stored = $this->bed->refreshTokenRepository()
                ->findByHash(RefreshTokenService::hash($created->token));
            self::assertNotNull($stored);
            self::assertTrue($stored->isRevoked());
        }
    }

    public function testRejectsAccountlessTokenAfterLastAccountIdSet(): void
    {
        $user = $this->bed->createUser(email: 'now-account@example.com');
        $accountId = $this->bed->createAccountFor($user->getId(), 'Account');
        $created = $this->bed->run(
            fn () => $this->bed->get(RefreshTokenService::class)->create($user->getId(), null),
        );
        $this->bed->run(fn () => $this->bed->userRepository()->updateLastAccountId($user->getId(), $accountId));

        $this->expectException(InvalidRefreshTokenException::class);

        $this->bed->get(UserRefreshUseCase::class)->execute(
            new UserRefreshModel(refreshToken: $created->token),
        );
    }

    public function testRejectsSoftDeletedUserAndRevokesFamily(): void
    {
        $user = $this->bed->createUser(email: 'deleted-user@example.com');
        $accountId = $this->bed->createOwnedAccount($user, 'Account');
        $created = $this->bed->run(
            fn () => $this->bed->get(RefreshTokenService::class)->create($user->getId(), $accountId),
        );
        $this->bed->run(fn () => $this->bed->userRepository()->delete($user));

        $this->expectException(InvalidRefreshTokenException::class);

        try {
            $this->bed->get(UserRefreshUseCase::class)->execute(
                new UserRefreshModel(refreshToken: $created->token),
            );
        } finally {
            $this->bed->clear();
            $stored = $this->bed->refreshTokenRepository()
                ->findByHash(RefreshTokenService::hash($created->token));
            self::assertNotNull($stored);
            self::assertTrue($stored->isRevoked());
        }
    }

    public function testRejectsUnknownToken(): void
    {
        $this->expectException(InvalidRefreshTokenException::class);

        $this->bed->get(UserRefreshUseCase::class)->execute(
            new UserRefreshModel(refreshToken: 'rt_unknown'),
        );
    }

    public function testRejectsRevokedToken(): void
    {
        $user = $this->bed->createUser(email: 'revoked@example.com');
        $created = $this->bed->run(
            fn () => $this->bed->get(RefreshTokenService::class)->create($user->getId(), null),
        );
        $this->bed->run(fn () => $this->bed->get(RefreshTokenService::class)->revoke($created->token));

        $this->expectException(InvalidRefreshTokenException::class);

        $this->bed->get(UserRefreshUseCase::class)->execute(
            new UserRefreshModel(refreshToken: $created->token),
        );
    }

    public function testRejectsExpiredTokenWithoutIssuingNewPair(): void
    {
        $user = $this->bed->createUser(email: 'expired-use-case@example.com');
        $plainToken = 'rt_expired-persisted';
        $tokenHash = RefreshTokenService::hash($plainToken);
        $this->bed->run(fn () => $this->bed->refreshTokenRepository()->save(RefreshTokenModel::create(
            userId: $user->getId(),
            accountId: null,
            tokenHash: $tokenHash,
            familyId: UidUtils::generateString(),
            expiresAt: new DateTimeImmutable('-1 minute'),
        )));

        $caught = null;
        try {
            $this->bed->get(UserRefreshUseCase::class)->execute(
                new UserRefreshModel(refreshToken: $plainToken),
            );
        } catch (InvalidRefreshTokenException $exception) {
            $caught = $exception;
        }

        self::assertInstanceOf(InvalidRefreshTokenException::class, $caught);
        self::assertNotNull($this->bed->refreshTokenRepository()->findByHash($tokenHash));

        $connection = $this->bed->get(EntityManagerInterface::class)->getConnection();
        $count = $connection->fetchOne(
            'SELECT COUNT(*) FROM refresh_tokens WHERE user_id = CAST(:userId AS uuid)',
            ['userId' => $user->getId()],
        );
        if (is_string($count) && ctype_digit($count)) {
            $count = (int) $count;
        }
        if (!is_int($count)) {
            self::fail('Refresh token count must be numeric.');
        }
        self::assertSame(1, $count);
    }
}
