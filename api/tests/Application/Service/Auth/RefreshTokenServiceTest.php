<?php

declare(strict_types=1);

namespace App\Tests\Application\Service\Auth;

use App\Application\Model\Auth\RefreshTokenModel;
use App\Application\Port\Auth\RefreshTokenRepositoryInterface;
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

        $created = $this->bed->run(fn () => $service->create($user->id));
        $this->assertStringStartsWith('rt_', $created->token);

        $rotated = $this->bed->run(fn () => $service->rotate($created->token));
        $this->assertNotNull($rotated);
        $this->assertNotSame($created->token, $rotated->token);
        $this->assertSame($user->id, $rotated->userId);
    }

    public function testRotatedTokenCannotBeReusedAndRevokesFamily(): void
    {
        $user = $this->bed->createUser(email: 'reuse@example.com');
        $service = $this->bed->get(RefreshTokenService::class);

        $created = $this->bed->run(fn () => $service->create($user->id));
        $rotated = $this->bed->run(fn () => $service->rotate($created->token));
        $this->assertNotNull($rotated);

        $this->assertNull(
            $this->bed->run(fn () => $service->rotate($created->token)),
            'Reused token must be rejected.',
        );
        $this->assertNull(
            $this->bed->run(fn () => $service->rotate($rotated->token)),
            'Family must be revoked after reuse.',
        );
    }

    public function testExpiredTokenIsRejected(): void
    {
        $user = $this->bed->createUser(email: 'expired@example.com');
        $repository = $this->bed->get(RefreshTokenRepositoryInterface::class);
        $service = $this->bed->get(RefreshTokenService::class);

        $plainToken = 'rt_expired-token';
        $this->bed->run(fn () => $repository->save(RefreshTokenModel::create(
            userId: $user->id,
            tokenHash: RefreshTokenService::hash($plainToken),
            familyId: UidUtils::generateString(),
            expiresAt: new DateTimeImmutable('-1 minute'),
        )));

        $this->assertNull($this->bed->run(fn () => $service->rotate($plainToken)));
    }

    public function testRevokeInvalidatesFamily(): void
    {
        $user = $this->bed->createUser(email: 'logout@example.com');
        $service = $this->bed->get(RefreshTokenService::class);

        $created = $this->bed->run(fn () => $service->create($user->id));
        $this->bed->run(fn () => $service->revoke($created->token));

        $this->assertNull($this->bed->run(fn () => $service->rotate($created->token)));
    }

    public function testRevokeAllForUser(): void
    {
        $user = $this->bed->createUser(email: 'password-change@example.com');
        $service = $this->bed->get(RefreshTokenService::class);

        $first = $this->bed->run(fn () => $service->create($user->id));
        $second = $this->bed->run(fn () => $service->create($user->id));
        $this->bed->run(fn () => $service->revokeAllForUser($user->id));

        foreach ([$first, $second] as $created) {
            $this->assertNull($this->bed->run(fn () => $service->rotate($created->token)));
        }
    }
}
