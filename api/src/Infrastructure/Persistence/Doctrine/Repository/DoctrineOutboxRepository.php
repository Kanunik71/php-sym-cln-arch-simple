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

        $sql = strtr(
            <<<'SQL'
                SELECT {id}, {kind}, {payload}
                FROM {table}
                WHERE {processed_at} IS NULL
                  AND {available_at} <= :now
                  AND {attempts} < :maxAttempts
                ORDER BY {created_at}, {id}
                LIMIT :limit
                FOR UPDATE SKIP LOCKED
                SQL,
            [
                '{id}' => OutboxMessageEntity::COLUMN_ID,
                '{kind}' => OutboxMessageEntity::COLUMN_KIND,
                '{payload}' => OutboxMessageEntity::COLUMN_PAYLOAD,
                '{table}' => OutboxMessageEntity::TABLE,
                '{processed_at}' => OutboxMessageEntity::COLUMN_PROCESSED_AT,
                '{available_at}' => OutboxMessageEntity::COLUMN_AVAILABLE_AT,
                '{attempts}' => OutboxMessageEntity::COLUMN_ATTEMPTS,
                '{created_at}' => OutboxMessageEntity::COLUMN_CREATED_AT,
            ],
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

        $sql = strtr(
            'UPDATE {table} SET {processed_at} = :now WHERE {id} = :id AND {processed_at} IS NULL',
            [
                '{table}' => OutboxMessageEntity::TABLE,
                '{processed_at}' => OutboxMessageEntity::COLUMN_PROCESSED_AT,
                '{id}' => OutboxMessageEntity::COLUMN_ID,
            ],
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

        $sql = strtr(
            'UPDATE {table} SET {attempts} = {attempts} + 1, {last_error} = :error, {available_at} = :availableAt WHERE {id} = :id AND {processed_at} IS NULL',
            [
                '{table}' => OutboxMessageEntity::TABLE,
                '{attempts}' => OutboxMessageEntity::COLUMN_ATTEMPTS,
                '{last_error}' => OutboxMessageEntity::COLUMN_LAST_ERROR,
                '{available_at}' => OutboxMessageEntity::COLUMN_AVAILABLE_AT,
                '{id}' => OutboxMessageEntity::COLUMN_ID,
                '{processed_at}' => OutboxMessageEntity::COLUMN_PROCESSED_AT,
            ],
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

        $sql = strtr(
            'DELETE FROM {table} WHERE {processed_at} IS NOT NULL AND {processed_at} < :before',
            [
                '{table}' => OutboxMessageEntity::TABLE,
                '{processed_at}' => OutboxMessageEntity::COLUMN_PROCESSED_AT,
            ],
        );

        $deleted = $connection->executeStatement(
            $sql,
            ['before' => $before],
            ['before' => Types::DATETIME_IMMUTABLE],
        );

        return is_int($deleted) ? $deleted : 0;
    }
}
