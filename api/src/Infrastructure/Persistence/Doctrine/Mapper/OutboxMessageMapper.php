<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Mapper;

use App\Application\Enum\Outbox\OutboxTypeEnum;
use App\Application\Model\Outbox\OutboxIntentModel;
use App\Infrastructure\Persistence\Doctrine\Entity\OutboxMessageEntity;
use App\Infrastructure\Persistence\Doctrine\Utils\DoctrineUuidUtils;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use LogicException;

/**
 * Maps an outbox row returned by the relay query to the worker intent model.
 * The payload stays opaque here; it is decoded by the handler for its type.
 */
final class OutboxMessageMapper
{
    /**
     * @param array<string, mixed> $row
     */
    public function toIntent(array $row, AbstractPlatform $platform): OutboxIntentModel
    {
        return new OutboxIntentModel(
            id: DoctrineUuidUtils::binaryToString($row[OutboxMessageEntity::COLUMN_ID] ?? null, $platform),
            type: $this->typeField($row),
            payload: $this->stringField($row, OutboxMessageEntity::COLUMN_PAYLOAD),
            attempts: $this->intField($row, OutboxMessageEntity::COLUMN_ATTEMPTS),
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    private function typeField(array $row): OutboxTypeEnum
    {
        $value = $this->stringField($row, OutboxMessageEntity::COLUMN_TYPE);

        return OutboxTypeEnum::tryFrom($value)
            ?? throw new LogicException(sprintf('Outbox column "%s" has unsupported type "%s".', OutboxMessageEntity::COLUMN_TYPE, $value));
    }

    /**
     * @param array<string, mixed> $row
     */
    private function stringField(array $row, string $field): string
    {
        $value = $row[$field] ?? null;

        if (!is_string($value)) {
            throw new LogicException(sprintf('Outbox column "%s" must be a string.', $field));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function intField(array $row, string $field): int
    {
        $value = $row[$field] ?? null;

        if (is_int($value) && $value >= 0) {
            return $value;
        }

        if (is_string($value) && ctype_digit($value)) {
            return (int) $value;
        }

        throw new LogicException(sprintf('Outbox column "%s" must be a non-negative integer.', $field));
    }
}
