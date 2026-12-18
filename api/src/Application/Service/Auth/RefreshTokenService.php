<?php

declare(strict_types=1);

namespace App\Application\Service\Auth;

use App\Application\Model\Auth\RefreshTokenCreatedModel;
use App\Application\Model\Auth\RefreshTokenModel;
use App\Application\Port\Auth\RefreshTokenRepositoryInterface;
use App\Shared\Utils\UidUtils;
use DateInterval;
use DateTimeImmutable;

final readonly class RefreshTokenService
{
    private const PREFIX = 'rt_';

    private const RANDOM_BYTES = 32;

    public function __construct(
        private RefreshTokenRepositoryInterface $repository,
        private int $ttlSeconds,
    ) {
    }

    public function create(string $userId): RefreshTokenCreatedModel
    {
        return $this->createToken(
            userId: $userId,
            familyId: UidUtils::generateString(),
            now: new DateTimeImmutable(),
        );
    }

    /**
     * @return RefreshTokenCreatedModel|null null when the presented token is unknown, expired, revoked or reused
     */
    public function rotate(string $plainToken): ?RefreshTokenCreatedModel
    {
        $now = new DateTimeImmutable();
        $stored = $this->repository->findByHash(self::hash($plainToken));

        if ($stored === null) {
            return null;
        }

        if ($stored->isRevoked()) {
            $this->repository->revokeFamily($stored->familyId, $now);

            return null;
        }

        if (!$stored->isActive($now)) {
            return null;
        }

        if (!$this->repository->revokeIfActive($stored->id, $now)) {
            $this->repository->revokeFamily($stored->familyId, $now);

            return null;
        }

        return $this->createToken(
            userId: $stored->userId,
            familyId: $stored->familyId,
            now: $now,
        );
    }

    public function revoke(string $plainToken): void
    {
        $stored = $this->repository->findByHash(self::hash($plainToken));

        if ($stored === null) {
            return;
        }

        $this->repository->revokeFamily($stored->familyId, new DateTimeImmutable());
    }

    public function revokeAllForUser(string $userId): void
    {
        $this->repository->revokeAllForUser($userId, new DateTimeImmutable());
    }

    public static function hash(string $plainToken): string
    {
        return hash('sha256', $plainToken);
    }

    private function createToken(
        string $userId,
        string $familyId,
        DateTimeImmutable $now,
    ): RefreshTokenCreatedModel {
        $plainToken = self::generatePlainToken();
        $expiresAt = $now->add(new DateInterval(sprintf('PT%dS', $this->ttlSeconds)));

        $this->repository->save(RefreshTokenModel::create(
            userId: $userId,
            tokenHash: self::hash($plainToken),
            familyId: $familyId,
            expiresAt: $expiresAt,
        ));

        return new RefreshTokenCreatedModel(
            userId: $userId,
            token: $plainToken,
            expiresAt: $expiresAt,
        );
    }

    private static function generatePlainToken(): string
    {
        $random = rtrim(strtr(base64_encode(random_bytes(self::RANDOM_BYTES)), '+/', '-_'), '=');

        return self::PREFIX.$random;
    }
}
