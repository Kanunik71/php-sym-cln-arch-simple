<?php

declare(strict_types=1);

namespace App\Tests\Application\UseCase\User\Action;

use App\Application\Model\Auth\RefreshTokenModel;
use App\Application\Port\Auth\RefreshTokenRepositoryInterface;
use App\Application\Port\Transaction\TransactionManagerInterface;
use App\Application\Service\Auth\RefreshTokenService;
use App\Application\UseCase\User\Action\UserRefreshTokenCleanupUseCase;
use App\Infrastructure\Persistence\Doctrine\Entity\RefreshTokenEntity;
use App\Shared\Utils\UidUtils;
use App\Tests\DatabaseTestCase;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;

final class UserRefreshTokenCleanupUseCaseTest extends DatabaseTestCase
{
    public function testDeletesOnlyExpiredAndRevokedBeyondRetention(): void
    {
        $user = $this->bed->createUser(email: 'cleanup@example.com');
        $repository = $this->bed->refreshTokenRepository();

        $expiredOld = $this->seedToken($repository, $user->getId(), new DateTimeImmutable('-8 days'));
        $expiredRecent = $this->seedToken($repository, $user->getId(), new DateTimeImmutable('-1 day'));
        $revokedOld = $this->seedToken($repository, $user->getId(), new DateTimeImmutable('+29 days'));
        $this->markRevoked($revokedOld->tokenHash, new DateTimeImmutable('-8 days'));
        $revokedRecent = $this->seedToken($repository, $user->getId(), new DateTimeImmutable('+29 days'));
        $this->markRevoked($revokedRecent->tokenHash, new DateTimeImmutable('-1 day'));
        $active = $this->seedToken($repository, $user->getId(), new DateTimeImmutable('+29 days'));

        $deleted = $this->bed->get(UserRefreshTokenCleanupUseCase::class)->execute();

        self::assertSame(2, $deleted);

        $this->bed->clear();
        self::assertNull($repository->findByHash($expiredOld->tokenHash));
        self::assertNull($repository->findByHash($revokedOld->tokenHash));
        self::assertNotNull($repository->findByHash($expiredRecent->tokenHash));
        self::assertNotNull($repository->findByHash($revokedRecent->tokenHash));
        self::assertNotNull($repository->findByHash($active->tokenHash));
    }

    public function testDeletesInBatchesByConfiguredBatchSize(): void
    {
        $user = $this->bed->createUser(email: 'batch@example.com');
        $repository = $this->bed->refreshTokenRepository();

        $tokens = [
            $this->seedToken($repository, $user->getId(), new DateTimeImmutable('-8 days')),
            $this->seedToken($repository, $user->getId(), new DateTimeImmutable('-9 days')),
            $this->seedToken($repository, $user->getId(), new DateTimeImmutable('-10 days')),
        ];

        $cleanup = new UserRefreshTokenCleanupUseCase(
            $repository,
            $this->bed->get(TransactionManagerInterface::class),
            cleanupRetentionSeconds: 604800,
            batchSize: 2,
            batchJitterMs: 0,
        );

        self::assertSame(3, $cleanup->execute());

        $this->bed->clear();
        foreach ($tokens as $token) {
            self::assertNull($repository->findByHash($token->tokenHash));
        }
    }

    private function seedToken(
        RefreshTokenRepositoryInterface $repository,
        string $userId,
        DateTimeImmutable $expiresAt,
    ): RefreshTokenModel {
        return $this->bed->run(fn () => $repository->save(RefreshTokenModel::create(
            userId: $userId,
            accountId: null,
            tokenHash: RefreshTokenService::hash('rt_'.UidUtils::generateString()),
            familyId: UidUtils::generateString(),
            expiresAt: $expiresAt,
        )));
    }

    private function markRevoked(string $tokenHash, DateTimeImmutable $revokedAt): void
    {
        $connection = $this->bed->get(EntityManagerInterface::class)->getConnection();
        $sql = strtr(
            'UPDATE {table} SET {revoked_at} = :revokedAt WHERE {token_hash} = :tokenHash',
            [
                '{table}' => RefreshTokenEntity::TABLE,
                '{revoked_at}' => RefreshTokenEntity::COLUMN_REVOKED_AT,
                '{token_hash}' => RefreshTokenEntity::COLUMN_TOKEN_HASH,
            ],
        );

        $connection->executeStatement(
            $sql,
            [
                'revokedAt' => $revokedAt,
                'tokenHash' => $tokenHash,
            ],
            [
                'revokedAt' => Types::DATETIME_IMMUTABLE,
            ],
        );
    }
}
