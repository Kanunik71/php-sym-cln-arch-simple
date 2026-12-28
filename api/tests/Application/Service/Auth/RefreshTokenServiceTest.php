<?php

declare(strict_types=1);

namespace App\Tests\Application\Service\Auth;

use App\Application\Model\Auth\RefreshTokenModel;
use App\Application\Service\Auth\RefreshTokenService;
use App\Shared\Utils\UidUtils;
use App\Tests\DatabaseTestCase;
use DateTimeImmutable;

final class RefreshTokenServiceTest extends DatabaseTestCase
{
    public function testCreatesAndRotates(): void
    {
        $user = $this->bed->createUser(email: 'refresh@example.com');
        $service = $this->bed->get(RefreshTokenService::class);

        $created = $this->bed->run(fn () => $service->create($user->id, null));
        $this->assertStringStartsWith('rt_', $created->token);
        $this->assertNull($created->accountId);

        $stored = $this->bed->refreshTokenRepository()->findByHash(RefreshTokenService::hash($created->token));
        self::assertNotNull($stored);

        $rotated = $this->bed->run(fn () => $service->issueRotated($stored));
        $this->assertNotNull($rotated);
        $this->assertNotSame($created->token, $rotated->token);
        $this->assertSame($user->id, $rotated->userId);
        $this->assertNull($rotated->accountId);
    }

    public function testPreservesAccountIdAcrossRotation(): void
    {
        $user = $this->bed->createUser(email: 'account-refresh@example.com');
        $accountId = $this->bed->createOwnedAccount($user);
        $service = $this->bed->get(RefreshTokenService::class);

        $created = $this->bed->run(fn () => $service->create($user->id, $accountId));
        $this->assertSame($accountId, $created->accountId);

        $stored = $this->bed->refreshTokenRepository()->findByHash(RefreshTokenService::hash($created->token));
        self::assertNotNull($stored);

        $rotated = $this->bed->run(fn () => $service->issueRotated($stored));
        $this->assertNotNull($rotated);
        $this->assertSame($accountId, $rotated->accountId);
    }

    public function testRotatedTokenCannotBeReusedAndRevokesFamily(): void
    {
        $user = $this->bed->createUser(email: 'reuse@example.com');
        $service = $this->bed->get(RefreshTokenService::class);

        $created = $this->bed->run(fn () => $service->create($user->id, null));
        $stored = $this->bed->refreshTokenRepository()->findByHash(RefreshTokenService::hash($created->token));
        self::assertNotNull($stored);

        $rotated = $this->bed->run(fn () => $service->issueRotated($stored));
        $this->assertNotNull($rotated);

        $this->assertNull(
            $this->bed->run(fn () => $service->issueRotated($stored)),
            'Reused token must be rejected.',
        );

        $rotatedStored = $this->bed->refreshTokenRepository()->findByHash(RefreshTokenService::hash($rotated->token));
        self::assertNotNull($rotatedStored);
        $this->assertNull(
            $this->bed->run(fn () => $service->issueRotated($rotatedStored)),
            'Family must be revoked after reuse.',
        );
    }

    public function testExpiredTokenIsNotActive(): void
    {
        $user = $this->bed->createUser(email: 'expired@example.com');
        $repository = $this->bed->refreshTokenRepository();

        $plainToken = 'rt_expired-token';
        $this->bed->run(fn () => $repository->save(RefreshTokenModel::create(
            userId: $user->id,
            accountId: null,
            tokenHash: RefreshTokenService::hash($plainToken),
            familyId: UidUtils::generateString(),
            expiresAt: new DateTimeImmutable('-1 minute'),
        )));

        $stored = $repository->findByHash(RefreshTokenService::hash($plainToken));
        self::assertNotNull($stored);
        self::assertFalse($stored->isActive(new DateTimeImmutable()));
    }

    public function testRevokeInvalidatesFamily(): void
    {
        $user = $this->bed->createUser(email: 'logout@example.com');
        $service = $this->bed->get(RefreshTokenService::class);

        $created = $this->bed->run(fn () => $service->create($user->id, null));
        $this->bed->run(fn () => $service->revoke($created->token));
        $this->bed->clear();

        $stored = $this->bed->refreshTokenRepository()->findByHash(RefreshTokenService::hash($created->token));
        self::assertNotNull($stored);
        self::assertTrue($stored->isRevoked());
    }

    public function testRevokeAllForUser(): void
    {
        $user = $this->bed->createUser(email: 'password-change@example.com');
        $service = $this->bed->get(RefreshTokenService::class);

        $first = $this->bed->run(fn () => $service->create($user->id, null));
        $second = $this->bed->run(fn () => $service->create($user->id, null));
        $this->bed->run(fn () => $service->revokeAllForUser($user->id));
        $this->bed->clear();

        foreach ([$first, $second] as $created) {
            $stored = $this->bed->refreshTokenRepository()->findByHash(RefreshTokenService::hash($created->token));
            self::assertNotNull($stored);
            self::assertTrue($stored->isRevoked());
        }
    }
}
