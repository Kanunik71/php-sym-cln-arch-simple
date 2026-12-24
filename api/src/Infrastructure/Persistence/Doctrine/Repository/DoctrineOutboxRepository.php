<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Repository;

use App\Application\Enum\Outbox\OutboxTypeEnum;
use App\Application\Model\Outbox\OutboxClaimModel;
use App\Application\Model\Outbox\OutboxMessageModel;
use App\Application\Port\Outbox\OutboxRelayRepositoryInterface;
use App\Application\Port\Outbox\OutboxWriterInterface;
use App\Infrastructure\Outbox\OutboxPayloadMapper;
use App\Infrastructure\Persistence\Doctrine\Entity\OutboxMessageEntity;
use App\Infrastructure\Persistence\Doctrine\Mapper\OutboxMessageMapper;
use App\Infrastructure\Persistence\Doctrine\Utils\DoctrineUuidUtils;
use App\Shared\Utils\UidUtils;
use DateTimeImmutable;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;

final readonly class DoctrineOutboxRepository implements OutboxWriterInterface, OutboxRelayRepositoryInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private OutboxMessageMapper $mapper,
        private OutboxPayloadMapper $payloadMapper,
    ) {
    }

    public function addMessage(OutboxTypeEnum $type, object $payload): void
    {
        $this->addMessages([new OutboxMessageModel($type, $payload)]);
    }

    /**
     * @param list<OutboxMessageModel> $messages
     */
    public function addMessages(array $messages): void
    {
        if ($messages === []) {
            return;
        }

        $this->insertMessages($messages, new DateTimeImmutable());
    }

    public function claimBatch(
        DateTimeImmutable $now,
        DateTimeImmutable $leaseUntil,
        int $limit,
        int $maxAttempts,
    ): OutboxClaimModel {
        $connection = $this->entityManager->getConnection();
        $platform = $connection->getDatabasePlatform();
        $claimToken = UidUtils::generate()->toRfc4122();

        $sql = strtr(
            <<<'SQL'
                UPDATE {table}
                SET {claimed_until} = :leaseUntil,
                    {claim_token} = :claimToken,
                    {attempts} = {attempts} + 1
                WHERE {id} IN (
                    SELECT {id}
                    FROM {table}
                    WHERE {processed_at} IS NULL
                      AND {failed_at} IS NULL
                      AND {available_at} <= :now
                      AND {attempts} < :maxAttempts
                      AND ({claimed_until} IS NULL OR {claimed_until} <= :now)
                    ORDER BY {created_at}, {id}
                    LIMIT :limit
                    FOR UPDATE SKIP LOCKED
                )
                RETURNING {id}, {type}, {payload}, {attempts}
                SQL,
            [
                '{id}' => OutboxMessageEntity::COLUMN_ID,
                '{type}' => OutboxMessageEntity::COLUMN_TYPE,
                '{payload}' => OutboxMessageEntity::COLUMN_PAYLOAD,
                '{table}' => OutboxMessageEntity::TABLE,
                '{processed_at}' => OutboxMessageEntity::COLUMN_PROCESSED_AT,
                '{failed_at}' => OutboxMessageEntity::COLUMN_FAILED_AT,
                '{claimed_until}' => OutboxMessageEntity::COLUMN_CLAIMED_UNTIL,
                '{claim_token}' => OutboxMessageEntity::COLUMN_CLAIM_TOKEN,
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
                'claimToken' => DoctrineUuidUtils::toDatabaseValue($claimToken, $platform),
                'now' => $now,
                'maxAttempts' => $maxAttempts,
                'limit' => $limit,
            ],
            [
                'leaseUntil' => Types::DATETIME_IMMUTABLE,
                'claimToken' => DoctrineUuidUtils::bindingType(),
                'now' => Types::DATETIME_IMMUTABLE,
                'maxAttempts' => ParameterType::INTEGER,
                'limit' => ParameterType::INTEGER,
            ],
        );

        $intents = [];
        foreach ($rows as $row) {
            $intents[] = $this->mapper->toIntent($row, $platform);
        }

        return new OutboxClaimModel($claimToken, $leaseUntil, $intents);
    }

    public function markUnsupportedDead(DateTimeImmutable $now, array $supportedTypes): int
    {
        if ($supportedTypes === []) {
            return 0;
        }

        $connection = $this->entityManager->getConnection();
        $placeholders = [];
        $params = ['now' => $now];
        $types = ['now' => Types::DATETIME_IMMUTABLE];

        foreach ($supportedTypes as $index => $supportedType) {
            $name = sprintf('supported%d', $index);
            $placeholders[] = ':'.$name;
            $params[$name] = $supportedType->value;
            $types[$name] = ParameterType::STRING;
        }

        $sql = strtr(
            <<<'SQL'
                UPDATE {table}
                SET {failed_at} = :now,
                    {last_error} = COALESCE({last_error}, 'Unsupported outbox intent type.'),
                    {claimed_until} = NULL,
                    {claim_token} = NULL
                WHERE {processed_at} IS NULL
                  AND {failed_at} IS NULL
                  AND {type} NOT IN ({supported})
                  AND ({claimed_until} IS NULL OR {claimed_until} <= :now)
                SQL,
            [
                '{table}' => OutboxMessageEntity::TABLE,
                '{failed_at}' => OutboxMessageEntity::COLUMN_FAILED_AT,
                '{last_error}' => OutboxMessageEntity::COLUMN_LAST_ERROR,
                '{claimed_until}' => OutboxMessageEntity::COLUMN_CLAIMED_UNTIL,
                '{claim_token}' => OutboxMessageEntity::COLUMN_CLAIM_TOKEN,
                '{processed_at}' => OutboxMessageEntity::COLUMN_PROCESSED_AT,
                '{type}' => OutboxMessageEntity::COLUMN_TYPE,
                '{supported}' => implode(', ', $placeholders),
            ],
        );

        $affected = $connection->executeStatement($sql, $params, $types);

        return is_int($affected) ? $affected : (int) $affected;
    }

    public function markExhaustedDead(DateTimeImmutable $now, int $maxAttempts): int
    {
        $connection = $this->entityManager->getConnection();

        $sql = strtr(
            <<<'SQL'
                UPDATE {table}
                SET {failed_at} = :now,
                    {last_error} = COALESCE({last_error}, 'Outbox attempts exhausted.'),
                    {claimed_until} = NULL,
                    {claim_token} = NULL
                WHERE {processed_at} IS NULL
                  AND {failed_at} IS NULL
                  AND {attempts} >= :maxAttempts
                  AND ({claimed_until} IS NULL OR {claimed_until} <= :now)
                SQL,
            [
                '{table}' => OutboxMessageEntity::TABLE,
                '{failed_at}' => OutboxMessageEntity::COLUMN_FAILED_AT,
                '{last_error}' => OutboxMessageEntity::COLUMN_LAST_ERROR,
                '{claimed_until}' => OutboxMessageEntity::COLUMN_CLAIMED_UNTIL,
                '{claim_token}' => OutboxMessageEntity::COLUMN_CLAIM_TOKEN,
                '{processed_at}' => OutboxMessageEntity::COLUMN_PROCESSED_AT,
                '{attempts}' => OutboxMessageEntity::COLUMN_ATTEMPTS,
            ],
        );

        $affected = $connection->executeStatement(
            $sql,
            [
                'now' => $now,
                'maxAttempts' => $maxAttempts,
            ],
            [
                'now' => Types::DATETIME_IMMUTABLE,
                'maxAttempts' => ParameterType::INTEGER,
            ],
        );

        return is_int($affected) ? $affected : (int) $affected;
    }

    public function markProcessed(string $id, string $claimToken): void
    {
        $connection = $this->entityManager->getConnection();
        $platform = $connection->getDatabasePlatform();

        $sql = strtr(
            'UPDATE {table} SET {processed_at} = :now, {claimed_until} = NULL, {claim_token} = NULL WHERE {id} = :id AND {claim_token} = :claimToken AND {processed_at} IS NULL AND {failed_at} IS NULL',
            [
                '{table}' => OutboxMessageEntity::TABLE,
                '{processed_at}' => OutboxMessageEntity::COLUMN_PROCESSED_AT,
                '{claimed_until}' => OutboxMessageEntity::COLUMN_CLAIMED_UNTIL,
                '{claim_token}' => OutboxMessageEntity::COLUMN_CLAIM_TOKEN,
                '{id}' => OutboxMessageEntity::COLUMN_ID,
                '{failed_at}' => OutboxMessageEntity::COLUMN_FAILED_AT,
            ],
        );

        $connection->executeStatement(
            $sql,
            [
                'now' => new DateTimeImmutable(),
                'id' => DoctrineUuidUtils::toDatabaseValue($id, $platform),
                'claimToken' => DoctrineUuidUtils::toDatabaseValue($claimToken, $platform),
            ],
            [
                'now' => Types::DATETIME_IMMUTABLE,
                'id' => DoctrineUuidUtils::bindingType(),
                'claimToken' => DoctrineUuidUtils::bindingType(),
            ],
        );
    }

    public function markFailed(
        string $id,
        string $error,
        DateTimeImmutable $availableAt,
        string $claimToken,
    ): void {
        $connection = $this->entityManager->getConnection();
        $platform = $connection->getDatabasePlatform();

        $sql = strtr(
            'UPDATE {table} SET {last_error} = :error, {available_at} = :availableAt, {claimed_until} = NULL, {claim_token} = NULL WHERE {id} = :id AND {claim_token} = :claimToken AND {processed_at} IS NULL AND {failed_at} IS NULL',
            [
                '{table}' => OutboxMessageEntity::TABLE,
                '{last_error}' => OutboxMessageEntity::COLUMN_LAST_ERROR,
                '{available_at}' => OutboxMessageEntity::COLUMN_AVAILABLE_AT,
                '{claimed_until}' => OutboxMessageEntity::COLUMN_CLAIMED_UNTIL,
                '{claim_token}' => OutboxMessageEntity::COLUMN_CLAIM_TOKEN,
                '{id}' => OutboxMessageEntity::COLUMN_ID,
                '{processed_at}' => OutboxMessageEntity::COLUMN_PROCESSED_AT,
                '{failed_at}' => OutboxMessageEntity::COLUMN_FAILED_AT,
            ],
        );

        $connection->executeStatement(
            $sql,
            [
                'error' => $error,
                'availableAt' => $availableAt,
                'id' => DoctrineUuidUtils::toDatabaseValue($id, $platform),
                'claimToken' => DoctrineUuidUtils::toDatabaseValue($claimToken, $platform),
            ],
            [
                'error' => ParameterType::STRING,
                'availableAt' => Types::DATETIME_IMMUTABLE,
                'id' => DoctrineUuidUtils::bindingType(),
                'claimToken' => DoctrineUuidUtils::bindingType(),
            ],
        );
    }

    public function markDead(string $id, string $error, string $claimToken): void
    {
        $connection = $this->entityManager->getConnection();
        $platform = $connection->getDatabasePlatform();

        $sql = strtr(
            'UPDATE {table} SET {failed_at} = :now, {last_error} = :error, {claimed_until} = NULL, {claim_token} = NULL WHERE {id} = :id AND {claim_token} = :claimToken AND {processed_at} IS NULL AND {failed_at} IS NULL',
            [
                '{table}' => OutboxMessageEntity::TABLE,
                '{failed_at}' => OutboxMessageEntity::COLUMN_FAILED_AT,
                '{last_error}' => OutboxMessageEntity::COLUMN_LAST_ERROR,
                '{claimed_until}' => OutboxMessageEntity::COLUMN_CLAIMED_UNTIL,
                '{claim_token}' => OutboxMessageEntity::COLUMN_CLAIM_TOKEN,
                '{id}' => OutboxMessageEntity::COLUMN_ID,
                '{processed_at}' => OutboxMessageEntity::COLUMN_PROCESSED_AT,
            ],
        );

        $connection->executeStatement(
            $sql,
            [
                'now' => new DateTimeImmutable(),
                'error' => $error,
                'id' => DoctrineUuidUtils::toDatabaseValue($id, $platform),
                'claimToken' => DoctrineUuidUtils::toDatabaseValue($claimToken, $platform),
            ],
            [
                'now' => Types::DATETIME_IMMUTABLE,
                'error' => ParameterType::STRING,
                'id' => DoctrineUuidUtils::bindingType(),
                'claimToken' => DoctrineUuidUtils::bindingType(),
            ],
        );
    }

    public function deleteFinishedBefore(
        DateTimeImmutable $processedBefore,
        DateTimeImmutable $deadBefore,
        int $limit,
    ): int {
        $connection = $this->entityManager->getConnection();

        $sql = strtr(
            <<<'SQL'
                DELETE FROM {table}
                WHERE {id} IN (
                    SELECT {id}
                    FROM {table}
                    WHERE ({processed_at} IS NOT NULL AND {processed_at} < :processedBefore)
                       OR ({failed_at} IS NOT NULL AND {failed_at} < :deadBefore)
                    LIMIT :limit
                    FOR UPDATE SKIP LOCKED
                )
                SQL,
            [
                '{table}' => OutboxMessageEntity::TABLE,
                '{id}' => OutboxMessageEntity::COLUMN_ID,
                '{processed_at}' => OutboxMessageEntity::COLUMN_PROCESSED_AT,
                '{failed_at}' => OutboxMessageEntity::COLUMN_FAILED_AT,
            ],
        );

        $deleted = $connection->executeStatement(
            $sql,
            [
                'processedBefore' => $processedBefore,
                'deadBefore' => $deadBefore,
                'limit' => $limit,
            ],
            [
                'processedBefore' => Types::DATETIME_IMMUTABLE,
                'deadBefore' => Types::DATETIME_IMMUTABLE,
                'limit' => ParameterType::INTEGER,
            ],
        );

        return is_int($deleted) ? $deleted : (int) $deleted;
    }

    /**
     * @param list<OutboxMessageModel> $messages
     */
    private function insertMessages(array $messages, DateTimeImmutable $now): void
    {
        $connection = $this->entityManager->getConnection();
        $platform = $connection->getDatabasePlatform();

        $valueGroups = [];
        $params = [];
        $types = [];

        foreach ($messages as $message) {
            $payload = $this->payloadMapper->encode($message->type, $message->payload);
            $valueGroups[] = '(?, ?, ?, ?, ?, ?)';

            $params[] = DoctrineUuidUtils::toDatabaseValue(UidUtils::generate()->toRfc4122(), $platform);
            $params[] = $message->type->value;
            $params[] = $payload;
            $params[] = $now;
            $params[] = $now;
            $params[] = 0;

            $types[] = DoctrineUuidUtils::bindingType();
            $types[] = ParameterType::STRING;
            $types[] = ParameterType::STRING;
            $types[] = Types::DATETIME_IMMUTABLE;
            $types[] = Types::DATETIME_IMMUTABLE;
            $types[] = ParameterType::INTEGER;
        }

        $sql = strtr(
            <<<'SQL'
                INSERT INTO {table} ({id}, {type}, {payload}, {created_at}, {available_at}, {attempts})
                VALUES {values}
                SQL,
            [
                '{table}' => OutboxMessageEntity::TABLE,
                '{id}' => OutboxMessageEntity::COLUMN_ID,
                '{type}' => OutboxMessageEntity::COLUMN_TYPE,
                '{payload}' => OutboxMessageEntity::COLUMN_PAYLOAD,
                '{created_at}' => OutboxMessageEntity::COLUMN_CREATED_AT,
                '{available_at}' => OutboxMessageEntity::COLUMN_AVAILABLE_AT,
                '{attempts}' => OutboxMessageEntity::COLUMN_ATTEMPTS,
                '{values}' => implode(', ', $valueGroups),
            ],
        );

        $connection->executeStatement($sql, $params, $types);
    }
}
