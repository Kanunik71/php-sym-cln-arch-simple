<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Repository;

use App\Application\Model\Auth\RefreshTokenModel;
use App\Application\Port\Auth\RefreshTokenRepositoryInterface;
use App\Infrastructure\Persistence\Doctrine\Entity\RefreshTokenEntity;
use App\Infrastructure\Persistence\Doctrine\Entity\UserEntity;
use App\Infrastructure\Persistence\Doctrine\Mapper\RefreshTokenMapper;
use DateTimeImmutable;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

final readonly class DoctrineRefreshTokenRepository implements RefreshTokenRepositoryInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private RefreshTokenMapper $mapper,
    ) {
    }

    public function save(RefreshTokenModel $token): RefreshTokenModel
    {
        $entity = $this->entityManager->find(
            RefreshTokenEntity::class,
            Uuid::fromString($token->id),
        );

        $entity = $this->mapper->toEntity($token, $entity);
        $this->entityManager->persist($entity);

        return $this->mapper->toModel($entity);
    }

    public function findByHash(string $tokenHash): ?RefreshTokenModel
    {
        $entity = $this->entityManager
            ->getRepository(RefreshTokenEntity::class)
            ->findOneBy([RefreshTokenEntity::FIELD_TOKEN_HASH => $tokenHash]);

        return $entity !== null ? $this->mapper->toModel($entity) : null;
    }

    public function revokeIfActive(string $id, DateTimeImmutable $now): bool
    {
        $updated = $this->entityManager->createQueryBuilder()
            ->update(RefreshTokenEntity::class, 'rt')
            ->set('rt.'.RefreshTokenEntity::FIELD_REVOKED_AT, ':now')
            ->where('rt.'.RefreshTokenEntity::FIELD_ID.' = :id')
            ->andWhere('rt.'.RefreshTokenEntity::FIELD_REVOKED_AT.' IS NULL')
            ->andWhere('rt.'.RefreshTokenEntity::FIELD_EXPIRES_AT.' > :now')
            ->setParameter('id', Uuid::fromString($id), 'uuid')
            ->setParameter('now', $now)
            ->getQuery()
            ->execute();

        return $updated > 0;
    }

    public function revokeFamily(string $familyId, DateTimeImmutable $now): void
    {
        $this->entityManager->createQueryBuilder()
            ->update(RefreshTokenEntity::class, 'rt')
            ->set('rt.'.RefreshTokenEntity::FIELD_REVOKED_AT, ':now')
            ->where('rt.'.RefreshTokenEntity::FIELD_FAMILY_ID.' = :familyId')
            ->andWhere('rt.'.RefreshTokenEntity::FIELD_REVOKED_AT.' IS NULL')
            ->setParameter('familyId', Uuid::fromString($familyId), 'uuid')
            ->setParameter('now', $now)
            ->getQuery()
            ->execute();
    }

    public function revokeAllForUser(string $userId, DateTimeImmutable $now): void
    {
        $this->entityManager->createQueryBuilder()
            ->update(RefreshTokenEntity::class, 'rt')
            ->set('rt.'.RefreshTokenEntity::FIELD_REVOKED_AT, ':now')
            ->where('rt.'.RefreshTokenEntity::FIELD_USER_ID.' = :userId')
            ->andWhere('rt.'.RefreshTokenEntity::FIELD_REVOKED_AT.' IS NULL')
            ->setParameter('userId', Uuid::fromString($userId), 'uuid')
            ->setParameter('now', $now)
            ->getQuery()
            ->execute();
    }

    public function deleteAllForUser(string $userId): void
    {
        $this->entityManager->createQueryBuilder()
            ->delete(RefreshTokenEntity::class, 'rt')
            ->where('rt.'.RefreshTokenEntity::FIELD_USER_ID.' = :userId')
            ->setParameter('userId', Uuid::fromString($userId), 'uuid')
            ->getQuery()
            ->execute();
    }

    public function deleteAllForAccount(string $accountId): void
    {
        $this->entityManager->createQueryBuilder()
            ->delete(RefreshTokenEntity::class, 'rt')
            ->where('rt.'.RefreshTokenEntity::FIELD_ACCOUNT_ID.' = :accountId')
            ->setParameter('accountId', Uuid::fromString($accountId), 'uuid')
            ->getQuery()
            ->execute();
    }

    public function deleteAllForUserAndAccount(string $userId, string $accountId): void
    {
        $this->entityManager->createQueryBuilder()
            ->delete(RefreshTokenEntity::class, 'rt')
            ->where('rt.'.RefreshTokenEntity::FIELD_USER_ID.' = :userId')
            ->andWhere('rt.'.RefreshTokenEntity::FIELD_ACCOUNT_ID.' = :accountId')
            ->setParameter('userId', Uuid::fromString($userId), 'uuid')
            ->setParameter('accountId', Uuid::fromString($accountId), 'uuid')
            ->getQuery()
            ->execute();
    }

    public function deleteExpiredBatchBefore(DateTimeImmutable $threshold, int $limit): int
    {
        $connection = $this->entityManager->getConnection();

        $sql = strtr(
            <<<'SQL'
                WITH batch AS (
                    SELECT {id}
                    FROM {table}
                    WHERE {expires_at} < :threshold
                       OR ({revoked_at} IS NOT NULL AND {revoked_at} < :threshold)
                    ORDER BY {id}
                    LIMIT :limit
                    FOR UPDATE SKIP LOCKED
                )
                DELETE FROM {table}
                WHERE {id} IN (SELECT {id} FROM batch)
                SQL,
            [
                '{id}' => RefreshTokenEntity::COLUMN_ID,
                '{table}' => RefreshTokenEntity::TABLE,
                '{expires_at}' => RefreshTokenEntity::COLUMN_EXPIRES_AT,
                '{revoked_at}' => RefreshTokenEntity::COLUMN_REVOKED_AT,
            ],
        );

        $deleted = $connection->executeStatement(
            $sql,
            [
                'threshold' => $threshold,
                'limit' => $limit,
            ],
            [
                'threshold' => Types::DATETIME_IMMUTABLE,
                'limit' => ParameterType::INTEGER,
            ],
        );

        return is_int($deleted) ? $deleted : 0;
    }

    public function deleteOrphanedBatch(int $limit): int
    {
        $connection = $this->entityManager->getConnection();

        $sql = strtr(
            <<<'SQL'
                WITH batch AS (
                    SELECT rt.{refresh_token_id}
                    FROM {refresh_tokens} rt
                    WHERE NOT EXISTS (SELECT 1 FROM {users} u WHERE u.{user_id} = rt.{refresh_token_user_id})
                    ORDER BY rt.{refresh_token_id}
                    LIMIT :limit
                    FOR UPDATE SKIP LOCKED
                )
                DELETE FROM {refresh_tokens} rt
                USING batch b
                WHERE rt.{refresh_token_id} = b.{refresh_token_id}
                SQL,
            [
                '{refresh_tokens}' => RefreshTokenEntity::TABLE,
                '{refresh_token_id}' => RefreshTokenEntity::COLUMN_ID,
                '{refresh_token_user_id}' => RefreshTokenEntity::COLUMN_USER_ID,
                '{users}' => UserEntity::TABLE,
                '{user_id}' => UserEntity::COLUMN_ID,
            ],
        );

        $deleted = $connection->executeStatement($sql, ['limit' => $limit], ['limit' => ParameterType::INTEGER]);

        return is_int($deleted) ? $deleted : 0;
    }
}
