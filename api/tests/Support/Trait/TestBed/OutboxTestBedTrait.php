<?php

declare(strict_types=1);

namespace App\Tests\Support\Trait\TestBed;

use App\Application\Port\Outbox\OutboxRelayRepositoryInterface;
use App\Infrastructure\Persistence\Doctrine\Entity\OutboxMessageEntity;
use App\Infrastructure\Persistence\Doctrine\Utils\DoctrineUuidUtils;
use App\Shared\Utils\UidUtils;
use DateTimeImmutable;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;

trait OutboxTestBedTrait
{
    public function outboxRelayRepository(): OutboxRelayRepositoryInterface
    {
        return $this->outbox;
    }

    public function insertRawOutboxIntent(string $type, string $payload): string
    {
        $id = UidUtils::generateString();
        $now = new DateTimeImmutable();
        $connection = $this->get(EntityManagerInterface::class)->getConnection();
        $connection->executeStatement(
            strtr(
                'INSERT INTO {table} ({id}, {type}, {payload}, {created_at}, {available_at}, {attempts}) VALUES (CAST(:id AS uuid), :type, :payload, :created_at, :available_at, 0)',
                [
                    '{table}' => OutboxMessageEntity::TABLE,
                    '{id}' => OutboxMessageEntity::COLUMN_ID,
                    '{type}' => OutboxMessageEntity::COLUMN_TYPE,
                    '{payload}' => OutboxMessageEntity::COLUMN_PAYLOAD,
                    '{created_at}' => OutboxMessageEntity::COLUMN_CREATED_AT,
                    '{available_at}' => OutboxMessageEntity::COLUMN_AVAILABLE_AT,
                    '{attempts}' => OutboxMessageEntity::COLUMN_ATTEMPTS,
                ],
            ),
            [
                'id' => $id,
                'type' => $type,
                'payload' => $payload,
                'created_at' => $now,
                'available_at' => $now,
            ],
            [
                'id' => ParameterType::STRING,
                'type' => ParameterType::STRING,
                'payload' => ParameterType::STRING,
                'created_at' => Types::DATETIME_IMMUTABLE,
                'available_at' => Types::DATETIME_IMMUTABLE,
            ],
        );

        return $id;
    }

    /**
     * @param array<string, array{0: mixed, 1: ParameterType|string}> $columns
     */
    public function updateOutboxRow(string $id, array $columns): void
    {
        $connection = $this->get(EntityManagerInterface::class)->getConnection();
        $platform = $connection->getDatabasePlatform();
        $sets = [];
        $params = ['id' => DoctrineUuidUtils::toDatabaseValue($id, $platform)];
        $types = ['id' => DoctrineUuidUtils::bindingType()];

        foreach ($columns as $column => $value) {
            $sets[] = sprintf('%s = :%s', $column, $column);
            $params[$column] = $value[0];
            if ($value[1] === 'uuid') {
                if (!is_string($value[0])) {
                    throw new LogicException(sprintf('Column "%s" uuid value must be a string.', $column));
                }
                $params[$column] = DoctrineUuidUtils::toDatabaseValue($value[0], $platform);
                $types[$column] = DoctrineUuidUtils::bindingType();
            } else {
                $types[$column] = $value[1];
            }
        }

        $connection->executeStatement(
            strtr(
                'UPDATE {table} SET '.implode(', ', $sets).' WHERE {id} = :id',
                [
                    '{table}' => OutboxMessageEntity::TABLE,
                    '{id}' => OutboxMessageEntity::COLUMN_ID,
                ],
            ),
            $params,
            $types,
        );
    }

    /**
     * @return list<string>
     */
    public function outboxIds(): array
    {
        $ids = $this->get(EntityManagerInterface::class)->getConnection()->fetchFirstColumn(strtr(
            'SELECT {id} FROM {table} ORDER BY {id}',
            [
                '{id}' => OutboxMessageEntity::COLUMN_ID,
                '{table}' => OutboxMessageEntity::TABLE,
            ],
        ));

        $result = [];
        foreach ($ids as $id) {
            if (!is_string($id)) {
                throw new LogicException('outbox_messages.id must be a string.');
            }
            $result[] = $id;
        }

        return $result;
    }

    /**
     * @return array{
     *     attempts: int,
     *     processed_at: mixed,
     *     claimed_until: mixed,
     *     claim_token: mixed,
     *     failed_at: mixed,
     *     available_at: mixed,
     *     last_error: mixed
     * }
     */
    public function outboxRow(string $id): array
    {
        $connection = $this->get(EntityManagerInterface::class)->getConnection();
        $platform = $connection->getDatabasePlatform();
        $row = $connection->fetchAssociative(
            strtr(
                'SELECT {attempts}, {processed_at}, {claimed_until}, {claim_token}, {failed_at}, {available_at}, {last_error} FROM {table} WHERE {id} = :id',
                [
                    '{attempts}' => OutboxMessageEntity::COLUMN_ATTEMPTS,
                    '{processed_at}' => OutboxMessageEntity::COLUMN_PROCESSED_AT,
                    '{claimed_until}' => OutboxMessageEntity::COLUMN_CLAIMED_UNTIL,
                    '{claim_token}' => OutboxMessageEntity::COLUMN_CLAIM_TOKEN,
                    '{failed_at}' => OutboxMessageEntity::COLUMN_FAILED_AT,
                    '{available_at}' => OutboxMessageEntity::COLUMN_AVAILABLE_AT,
                    '{last_error}' => OutboxMessageEntity::COLUMN_LAST_ERROR,
                    '{id}' => OutboxMessageEntity::COLUMN_ID,
                    '{table}' => OutboxMessageEntity::TABLE,
                ],
            ),
            ['id' => DoctrineUuidUtils::toDatabaseValue($id, $platform)],
            ['id' => DoctrineUuidUtils::bindingType()],
        );
        if (!is_array($row)) {
            throw new LogicException('outbox_messages row must be an array.');
        }

        return [
            'attempts' => self::intValue($row['attempts'] ?? null, 'outbox_messages.attempts must be an int or a string.'),
            'processed_at' => $row['processed_at'] ?? null,
            'claimed_until' => $row['claimed_until'] ?? null,
            'claim_token' => $row['claim_token'] ?? null,
            'failed_at' => $row['failed_at'] ?? null,
            'available_at' => $row['available_at'] ?? null,
            'last_error' => $row['last_error'] ?? null,
        ];
    }

    public function outboxRowsCount(): int
    {
        $count = $this->get(EntityManagerInterface::class)->getConnection()->fetchOne(strtr(
            'SELECT COUNT(*) FROM {table}',
            ['{table}' => OutboxMessageEntity::TABLE],
        ));

        return self::intValue($count, 'COUNT(*) must be an int or a string.');
    }

    private static function intValue(mixed $value, string $message): int
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) && ctype_digit($value)) {
            return (int) $value;
        }

        throw new LogicException($message);
    }
}
