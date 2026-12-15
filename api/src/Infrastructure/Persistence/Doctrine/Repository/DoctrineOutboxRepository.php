<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Repository;

use App\Application\Port\Outbox\OutboxRepositoryInterface;
use App\Infrastructure\Persistence\Doctrine\Entity\OutboxMessageEntity;
use App\Infrastructure\Persistence\Doctrine\Mapper\OutboxMessageMapper;
use App\Infrastructure\Persistence\Doctrine\Utils\DoctrineUuidUtils;
use DateTimeImmutable;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Throwable;

final readonly class DoctrineOutboxRepository implements OutboxRepositoryInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private OutboxMessageMapper $mapper,
    ) {
    }

    public function addMessage(object $message): void
    {
        $this->entityManager->persist(
            $this->mapper->fromMessage($message, new DateTimeImmutable()),
        );
    }

    public function addStoragePurge(string $storageKey): void
    {
        $this->entityManager->persist(
            $this->mapper->fromStoragePurge($storageKey, new DateTimeImmutable()),
        );
    }

    public function claimBatch(
        DateTimeImmutable $now,
        int $limit,
        int $maxAttempts,
        DateTimeImmutable $failureAvailableAt,
    ): array {
        $connection = $this->entityManager->getConnection();
        $platform = $connection->getDatabasePlatform();

        $sql = sprintf(
            <<<'SQL'
                SELECT %s, %s, %s
                FROM %s
                WHERE %s IS NULL
                  AND %s <= :now
                  AND %s < :maxAttempts
                ORDER BY %s, %s
                LIMIT :limit
                FOR UPDATE SKIP LOCKED
                SQL,
            OutboxMessageEntity::COLUMN_ID,
            OutboxMessageEntity::COLUMN_KIND,
            OutboxMessageEntity::COLUMN_PAYLOAD,
            OutboxMessageEntity::TABLE,
            OutboxMessageEntity::COLUMN_PROCESSED_AT,
            OutboxMessageEntity::COLUMN_AVAILABLE_AT,
            OutboxMessageEntity::COLUMN_ATTEMPTS,
            OutboxMessageEntity::COLUMN_CREATED_AT,
            OutboxMessageEntity::COLUMN_ID,
        );

        /** @var list<array<string, mixed>> $rows */
        $rows = $connection->fetchAllAssociative(
            $sql,
            [
                'now' => $now,
                'maxAttempts' => $maxAttempts,
                'limit' => $limit,
            ],
            [
                'now' => Types::DATETIME_IMMUTABLE,
                'maxAttempts' => ParameterType::INTEGER,
                'limit' => ParameterType::INTEGER,
            ],
        );

        $intents = [];

        foreach ($rows as $row) {
            try {
                $intents[] = $this->mapper->toIntent($row, $platform);
            } catch (Throwable $exception) {
                $id = DoctrineUuidUtils::binaryToString(
                    $row[OutboxMessageEntity::COLUMN_ID] ?? null,
                    $platform,
                );
                $this->markFailed($id, $exception->getMessage(), $failureAvailableAt);
            }
        }

        return $intents;
    }

    public function markProcessed(string $id): void
    {
        $connection = $this->entityManager->getConnection();
        $platform = $connection->getDatabasePlatform();

        $sql = sprintf(
            'UPDATE %s SET %s = :now WHERE %s = :id AND %s IS NULL',
            OutboxMessageEntity::TABLE,
            OutboxMessageEntity::COLUMN_PROCESSED_AT,
            OutboxMessageEntity::COLUMN_ID,
            OutboxMessageEntity::COLUMN_PROCESSED_AT,
        );

        $connection->executeStatement(
            $sql,
            [
                'now' => new DateTimeImmutable(),
                'id' => DoctrineUuidUtils::toDatabaseValue($id, $platform),
            ],
            [
                'now' => Types::DATETIME_IMMUTABLE,
                'id' => DoctrineUuidUtils::bindingType(),
            ],
        );
    }

    public function markFailed(string $id, string $error, DateTimeImmutable $availableAt): void
    {
        $connection = $this->entityManager->getConnection();
        $platform = $connection->getDatabasePlatform();

        $sql = sprintf(
            'UPDATE %s SET %s = %s + 1, %s = :error, %s = :availableAt WHERE %s = :id AND %s IS NULL',
            OutboxMessageEntity::TABLE,
            OutboxMessageEntity::COLUMN_ATTEMPTS,
            OutboxMessageEntity::COLUMN_ATTEMPTS,
            OutboxMessageEntity::COLUMN_LAST_ERROR,
            OutboxMessageEntity::COLUMN_AVAILABLE_AT,
            OutboxMessageEntity::COLUMN_ID,
            OutboxMessageEntity::COLUMN_PROCESSED_AT,
        );

        $connection->executeStatement(
            $sql,
            [
                'error' => $error,
                'availableAt' => $availableAt,
                'id' => DoctrineUuidUtils::toDatabaseValue($id, $platform),
            ],
            [
                'error' => ParameterType::STRING,
                'availableAt' => Types::DATETIME_IMMUTABLE,
                'id' => DoctrineUuidUtils::bindingType(),
            ],
        );
    }

    public function deleteProcessedBefore(DateTimeImmutable $before): int
    {
        $connection = $this->entityManager->getConnection();

        $sql = sprintf(
            'DELETE FROM %s WHERE %s IS NOT NULL AND %s < :before',
            OutboxMessageEntity::TABLE,
            OutboxMessageEntity::COLUMN_PROCESSED_AT,
            OutboxMessageEntity::COLUMN_PROCESSED_AT,
        );

        $deleted = $connection->executeStatement(
            $sql,
            ['before' => $before],
            ['before' => Types::DATETIME_IMMUTABLE],
        );

        return is_int($deleted) ? $deleted : 0;
    }
}
