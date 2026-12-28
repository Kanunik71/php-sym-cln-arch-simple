<?php

declare(strict_types=1);

namespace App\Application\Service\Auth;

use App\Application\Model\Auth\RefreshTokenCreatedModel;
use App\Application\Model\Auth\RefreshTokenModel;
use App\Application\Port\Auth\RefreshTokenRepositoryInterface;
use App\Shared\Utils\DateUtils;
use App\Shared\Utils\UidUtils;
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

    public function create(string $userId, ?string $accountId): RefreshTokenCreatedModel
    {
        return $this->createToken(
            userId: $userId,
            accountId: $accountId,
            familyId: UidUtils::generateString(),
            now: new DateTimeImmutable(),
        );
    }

    public function findByPlainToken(string $plainToken): ?RefreshTokenModel
    {
        return $this->repository->findByHash(self::hash($plainToken));
    }

    /**
     * Rotates an already validated active stored token; returns null when the
     * conditional revoke lost a race (family is revoked in that case).
     */
    public function issueRotated(RefreshTokenModel $stored): ?RefreshTokenCreatedModel
    {
        $now = new DateTimeImmutable();

        if (!$this->repository->revokeIfActive($stored->id, $now)) {
            $this->repository->revokeFamily($stored->familyId, $now);

            return null;
        }

        return $this->createToken(
            userId: $stored->userId,
            accountId: $stored->accountId,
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

    public function revokeFamily(string $familyId): void
    {
        $this->repository->revokeFamily($familyId, new DateTimeImmutable());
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
        ?string $accountId,
        string $familyId,
        DateTimeImmutable $now,
    ): RefreshTokenCreatedModel {
        $plainToken = self::generatePlainToken();
        $expiresAt = DateUtils::addSeconds($now, $this->ttlSeconds);

        $this->repository->save(RefreshTokenModel::create(
            userId: $userId,
            accountId: $accountId,
            tokenHash: self::hash($plainToken),
            familyId: $familyId,
            expiresAt: $expiresAt,
        ));

        return new RefreshTokenCreatedModel(
            userId: $userId,
            accountId: $accountId,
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
