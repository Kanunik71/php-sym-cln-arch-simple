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
use Psr\Log\LoggerInterface;
use Throwable;

final readonly class DoctrineOutboxRepository implements OutboxRepositoryInterface
{
    private const BULK_CHUNK_SIZE = 500;

    public function __construct(
        private EntityManagerInterface $entityManager,
        private OutboxMessageMapper $mapper,
        private LoggerInterface $logger,
    ) {
    }

    public function addMessage(object $message): void
    {
        $this->addMessages([$message]);
    }

    public function addMessages(array $messages): void
    {
        if ($messages === []) {
            return;
        }

        $connection = $this->entityManager->getConnection();
        $platform = $connection->getDatabasePlatform();
        $now = new DateTimeImmutable();

        foreach (array_chunk($messages, self::BULK_CHUNK_SIZE) as $chunk) {
            $valueGroups = [];
            $params = [];
            $types = [];

            foreach ($chunk as $index => $message) {
                $entity = $this->mapper->fromMessage($message, $now);
                $prefix = 'm'.$index.'_';

                $valueGroups[] = sprintf(
                    '(:%1$sid, :%1$skind, :%1$spayload, :%1$screated_at, :%1$savailable_at, :%1$sattempts)',
                    $prefix,
                );
                $params[$prefix.'id'] = DoctrineUuidUtils::toDatabaseValue($entity->getId()->toRfc4122(), $platform);
                $types[$prefix.'id'] = DoctrineUuidUtils::bindingType();
                $params[$prefix.'kind'] = $entity->getKind()->value;
                $types[$prefix.'kind'] = ParameterType::STRING;
                $params[$prefix.'payload'] = $entity->getPayload();
                $types[$prefix.'payload'] = ParameterType::STRING;
                $params[$prefix.'created_at'] = $entity->getCreatedAt();
                $types[$prefix.'created_at'] = Types::DATETIME_IMMUTABLE;
                $params[$prefix.'available_at'] = $entity->getAvailableAt();
                $types[$prefix.'available_at'] = Types::DATETIME_IMMUTABLE;
                $params[$prefix.'attempts'] = $entity->getAttempts();
                $types[$prefix.'attempts'] = ParameterType::INTEGER;
            }

            $sql = strtr(
                'INSERT INTO {table} ({id}, {kind}, {payload}, {created_at}, {available_at}, {attempts}) VALUES ',
                [
                    '{table}' => OutboxMessageEntity::TABLE,
                    '{id}' => OutboxMessageEntity::COLUMN_ID,
                    '{kind}' => OutboxMessageEntity::COLUMN_KIND,
                    '{payload}' => OutboxMessageEntity::COLUMN_PAYLOAD,
                    '{created_at}' => OutboxMessageEntity::COLUMN_CREATED_AT,
                    '{available_at}' => OutboxMessageEntity::COLUMN_AVAILABLE_AT,
                    '{attempts}' => OutboxMessageEntity::COLUMN_ATTEMPTS,
                ],
            ).implode(', ', $valueGroups);

            $connection->executeStatement($sql, $params, $types);
        }
    }

    public function addStoragePurge(string $storageKey): void
    {
        $this->entityManager->persist(
            $this->mapper->fromStoragePurge($storageKey, new DateTimeImmutable()),
        );
    }

    public function addStoragePurges(array $storageKeys): void
    {
        if ($storageKeys === []) {
            return;
        }

        $now = new DateTimeImmutable();

        foreach ($storageKeys as $storageKey) {
            $this->entityManager->persist(
                $this->mapper->fromStoragePurge($storageKey, $now),
            );
        }
    }

    public function claimBatch(
        DateTimeImmutable $now,
        DateTimeImmutable $leaseUntil,
        int $limit,
        int $maxAttempts,
        DateTimeImmutable $failureAvailableAt,
    ): array {
        $connection = $this->entityManager->getConnection();
        $platform = $connection->getDatabasePlatform();

        $sql = strtr(
            <<<'SQL'
                UPDATE {table}
                SET {claimed_until} = :leaseUntil,
                    {attempts} = {attempts} + 1
                WHERE {id} IN (
                    SELECT {id}
                    FROM {table}
                    WHERE {processed_at} IS NULL
                      AND {available_at} <= :now
                      AND {attempts} < :maxAttempts
                      AND ({claimed_until} IS NULL OR {claimed_until} <= :now)
                    ORDER BY {created_at}, {id}
                    LIMIT :limit
                    FOR UPDATE SKIP LOCKED
                )
                RETURNING {id}, {kind}, {payload}, {attempts}
                SQL,
            [
                '{id}' => OutboxMessageEntity::COLUMN_ID,
                '{kind}' => OutboxMessageEntity::COLUMN_KIND,
                '{payload}' => OutboxMessageEntity::COLUMN_PAYLOAD,
                '{table}' => OutboxMessageEntity::TABLE,
                '{processed_at}' => OutboxMessageEntity::COLUMN_PROCESSED_AT,
                '{claimed_until}' => OutboxMessageEntity::COLUMN_CLAIMED_UNTIL,
                '{available_at}' => OutboxMessageEntity::COLUMN_AVAILABLE_AT,
                '{attempts}' => OutboxMessageEntity::COLUMN_ATTEMPTS,
                '{created_at}' => OutboxMessageEntity::COLUMN_CREATED_AT,
            ],
        );

        /** @var list<array<string, mixed>> $rows */
        $rows = $connection->fetchAllAssociative(
            $sql,
            [
                'leaseUntil' => $leaseUntil,
                'now' => $now,
                'maxAttempts' => $maxAttempts,
                'limit' => $limit,
            ],
            [
                'leaseUntil' => Types::DATETIME_IMMUTABLE,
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
                $this->logDecodeFailure($row, $id, $maxAttempts, $exception);
                $this->markFailed($id, $exception->getMessage(), $failureAvailableAt, $leaseUntil);
            }
        }

        return $intents;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function logDecodeFailure(array $row, string $id, int $maxAttempts, Throwable $exception): void
    {
        $rawKind = $row[OutboxMessageEntity::COLUMN_KIND] ?? null;
        $kind = is_string($rawKind) && $rawKind !== '' ? $rawKind : 'unknown';

        try {
            $attempts = $this->mapper->attemptsFromRow($row);
        } catch (Throwable) {
            // Corrupted attempts metadata must not abort the claim: mark the row failed and log it.
            $attempts = 0;
        }

        $context = [
            'intent_id' => $id,
            'kind' => $kind,
            'attempt' => $attempts,
            'max_attempts' => $maxAttempts,
            'exception' => $exception,
        ];

        if ($attempts >= $maxAttempts) {
            $this->logger->error('Outbox payload decode exhausted.', $context);

            return;
        }

        $this->logger->warning('Outbox payload decode failed.', $context);
    }

    public function markProcessed(string $id, DateTimeImmutable $claimedUntil): void
    {
        $connection = $this->entityManager->getConnection();
        $platform = $connection->getDatabasePlatform();

        $sql = strtr(
            'UPDATE {table} SET {processed_at} = :now, {claimed_until} = NULL WHERE {id} = :id AND {processed_at} IS NULL AND {claimed_until} = :claimedUntil',
            [
                '{table}' => OutboxMessageEntity::TABLE,
                '{processed_at}' => OutboxMessageEntity::COLUMN_PROCESSED_AT,
                '{claimed_until}' => OutboxMessageEntity::COLUMN_CLAIMED_UNTIL,
                '{id}' => OutboxMessageEntity::COLUMN_ID,
            ],
        );

        $connection->executeStatement(
            $sql,
            [
                'now' => new DateTimeImmutable(),
                'claimedUntil' => $claimedUntil,
                'id' => DoctrineUuidUtils::toDatabaseValue($id, $platform),
            ],
            [
                'now' => Types::DATETIME_IMMUTABLE,
                'claimedUntil' => Types::DATETIME_IMMUTABLE,
                'id' => DoctrineUuidUtils::bindingType(),
            ],
        );
    }

    public function markFailed(
        string $id,
        string $error,
        DateTimeImmutable $availableAt,
        DateTimeImmutable $claimedUntil,
    ): void {
        $connection = $this->entityManager->getConnection();
        $platform = $connection->getDatabasePlatform();

        $sql = strtr(
            'UPDATE {table} SET {last_error} = :error, {available_at} = :availableAt, {claimed_until} = NULL WHERE {id} = :id AND {processed_at} IS NULL AND {claimed_until} = :claimedUntil',
            [
                '{table}' => OutboxMessageEntity::TABLE,
                '{last_error}' => OutboxMessageEntity::COLUMN_LAST_ERROR,
                '{available_at}' => OutboxMessageEntity::COLUMN_AVAILABLE_AT,
                '{claimed_until}' => OutboxMessageEntity::COLUMN_CLAIMED_UNTIL,
                '{id}' => OutboxMessageEntity::COLUMN_ID,
                '{processed_at}' => OutboxMessageEntity::COLUMN_PROCESSED_AT,
            ],
        );

        $connection->executeStatement(
            $sql,
            [
                'error' => $error,
                'availableAt' => $availableAt,
                'claimedUntil' => $claimedUntil,
                'id' => DoctrineUuidUtils::toDatabaseValue($id, $platform),
            ],
            [
                'error' => ParameterType::STRING,
                'availableAt' => Types::DATETIME_IMMUTABLE,
                'claimedUntil' => Types::DATETIME_IMMUTABLE,
                'id' => DoctrineUuidUtils::bindingType(),
            ],
        );
    }

    public function deleteProcessedBefore(DateTimeImmutable $before, int $limit): int
    {
        $connection = $this->entityManager->getConnection();

        $sql = strtr(
            <<<'SQL'
                DELETE FROM {table}
                WHERE {id} IN (
                    SELECT {id}
                    FROM {table}
                    WHERE {processed_at} IS NOT NULL AND {processed_at} < :before
                    LIMIT :limit
                    FOR UPDATE SKIP LOCKED
                )
                SQL,
            [
                '{table}' => OutboxMessageEntity::TABLE,
                '{id}' => OutboxMessageEntity::COLUMN_ID,
                '{processed_at}' => OutboxMessageEntity::COLUMN_PROCESSED_AT,
            ],
        );

        $deleted = $connection->executeStatement(
            $sql,
            [
                'before' => $before,
                'limit' => $limit,
            ],
            [
                'before' => Types::DATETIME_IMMUTABLE,
                'limit' => ParameterType::INTEGER,
            ],
        );

        return is_int($deleted) ? $deleted : 0;
    }
}
