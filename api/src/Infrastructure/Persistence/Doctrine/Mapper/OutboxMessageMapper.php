<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Mapper;

use App\Application\Enum\Outbox\OutboxKindEnum;
use App\Application\Event\File\FileDetachedEvent;
use App\Application\Event\Task\TaskCreatedEvent;
use App\Application\Event\TaskGroup\TaskGroupRecalculationByGroupIdsRequestedEvent;
use App\Application\Event\TaskGroup\TaskGroupRecalculationByTaskRequestedEvent;
use App\Application\Event\User\UserRegisteredEvent;
use App\Application\Event\User\UserUpdatedEvent;
use App\Application\Model\Outbox\OutboxIntentModel;
use App\Infrastructure\Persistence\Doctrine\Entity\OutboxMessageEntity;
use App\Infrastructure\Persistence\Doctrine\Utils\DoctrineUuidUtils;
use DateTimeImmutable;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use LogicException;

/**
 * Maps outbox rows to/from Application intents. Messages are serialized by
 * class + public properties; only known event classes are accepted.
 */
final class OutboxMessageMapper
{
    /**
     * Old class name kept for pending outbox rows written before the
     * FileReleasedEvent -> FileDetachedEvent rename.
     */
    private const LEGACY_FILE_RELEASED_EVENT = 'App\\Application\\Event\\File\\FileReleasedEvent';

    /** @var list<class-string> */
    private const MESSAGE_CLASSES = [
        TaskCreatedEvent::class,
        FileDetachedEvent::class,
        TaskGroupRecalculationByGroupIdsRequestedEvent::class,
        TaskGroupRecalculationByTaskRequestedEvent::class,
        UserRegisteredEvent::class,
        UserUpdatedEvent::class,
    ];

    public function fromMessage(object $message, DateTimeImmutable $now): OutboxMessageEntity
    {
        $class = $message::class;

        if (!in_array($class, self::MESSAGE_CLASSES, true)) {
            throw new LogicException(sprintf('Unsupported outbox message class "%s".', $class));
        }

        return $this->entity(
            OutboxKindEnum::DispatchMessage,
            json_encode(['class' => $class, 'data' => $message], JSON_THROW_ON_ERROR),
            $now,
        );
    }

    public function fromStoragePurge(string $storageKey, DateTimeImmutable $now): OutboxMessageEntity
    {
        return $this->entity(
            OutboxKindEnum::StoragePurge,
            json_encode(['storageKey' => $storageKey], JSON_THROW_ON_ERROR),
            $now,
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    public function toIntent(array $row, AbstractPlatform $platform): OutboxIntentModel
    {
        $id = DoctrineUuidUtils::binaryToString($row[OutboxMessageEntity::COLUMN_ID] ?? null, $platform);
        $kind = OutboxKindEnum::from($this->stringField($row, OutboxMessageEntity::COLUMN_KIND));
        $attempts = $this->attemptsFromRow($row);

        $decoded = json_decode($this->stringField($row, OutboxMessageEntity::COLUMN_PAYLOAD), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) {
            throw new LogicException(sprintf('Outbox intent "%s" payload must be a JSON object.', $id));
        }

        /** @var array<string, mixed> $payload */
        $payload = $decoded;

        return match ($kind) {
            OutboxKindEnum::DispatchMessage => OutboxIntentModel::message(
                $id,
                $this->decodeMessage($this->stringField($payload, 'class'), $this->arrayField($payload, 'data')),
                $attempts,
            ),
            OutboxKindEnum::StoragePurge => OutboxIntentModel::storagePurge(
                $id,
                $this->stringField($payload, 'storageKey'),
                $attempts,
            ),
        };
    }

    /**
     * @param array<string, mixed> $row
     */
    public function attemptsFromRow(array $row): int
    {
        return $this->intField($row, OutboxMessageEntity::COLUMN_ATTEMPTS);
    }

    private function entity(OutboxKindEnum $kind, string $payload, DateTimeImmutable $now): OutboxMessageEntity
    {
        $entity = new OutboxMessageEntity();
        $entity
            ->setKind($kind)
            ->setPayload($payload)
            ->setCreatedAt($now)
            ->setAvailableAt($now);

        return $entity;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function decodeMessage(string $class, array $data): object
    {
        return match ($class) {
            TaskCreatedEvent::class => new TaskCreatedEvent(
                taskId: $this->stringField($data, 'taskId'),
                name: $this->stringField($data, 'name'),
                estimateTime: $this->intOrNullField($data, 'estimateTime'),
                parentId: $this->stringOrNullField($data, 'parentId'),
            ),
            FileDetachedEvent::class, self::LEGACY_FILE_RELEASED_EVENT => new FileDetachedEvent(
                fileId: $this->stringField($data, 'fileId'),
            ),
            TaskGroupRecalculationByGroupIdsRequestedEvent::class => new TaskGroupRecalculationByGroupIdsRequestedEvent(
                taskGroupIds: $this->stringListField($data, 'taskGroupIds'),
            ),
            TaskGroupRecalculationByTaskRequestedEvent::class => new TaskGroupRecalculationByTaskRequestedEvent(
                taskId: $this->stringField($data, 'taskId'),
            ),
            UserRegisteredEvent::class => new UserRegisteredEvent(
                userId: $this->stringField($data, 'userId'),
            ),
            UserUpdatedEvent::class => new UserUpdatedEvent(
                userId: $this->stringField($data, 'userId'),
            ),
            default => throw new LogicException(sprintf('Unsupported outbox message class "%s".', $class)),
        };
    }

    /**
     * @param array<string, mixed> $data
     */
    private function stringField(array $data, string $field): string
    {
        $value = $data[$field] ?? null;

        if (!is_string($value)) {
            throw new LogicException(sprintf('Outbox payload field "%s" must be a string.', $field));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function stringOrNullField(array $data, string $field): ?string
    {
        $value = $data[$field] ?? null;

        if ($value === null) {
            return null;
        }

        if (!is_string($value)) {
            throw new LogicException(sprintf('Outbox payload field "%s" must be a string or null.', $field));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function intField(array $data, string $field): int
    {
        $value = $data[$field] ?? null;

        if (is_int($value) && $value >= 0) {
            return $value;
        }

        if (is_string($value) && ctype_digit($value)) {
            return (int) $value;
        }

        throw new LogicException(sprintf('Outbox field "%s" must be a non-negative integer.', $field));
    }

    /**
     * @param array<string, mixed> $data
     */
    private function intOrNullField(array $data, string $field): ?int
    {
        $value = $data[$field] ?? null;

        if ($value === null) {
            return null;
        }

        if (!is_int($value)) {
            throw new LogicException(sprintf('Outbox payload field "%s" must be an integer or null.', $field));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return list<string>
     */
    private function stringListField(array $data, string $field): array
    {
        $value = $data[$field] ?? null;

        if (!is_array($value)) {
            throw new LogicException(sprintf('Outbox payload field "%s" must be a list.', $field));
        }

        $result = [];
        foreach ($value as $item) {
            if (!is_string($item)) {
                throw new LogicException(sprintf('Outbox payload field "%s" must contain strings.', $field));
            }

            $result[] = $item;
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private function arrayField(array $data, string $field): array
    {
        $value = $data[$field] ?? null;

        if (!is_array($value)) {
            throw new LogicException(sprintf('Outbox payload field "%s" must be an object.', $field));
        }

        $result = [];
        foreach ($value as $key => $item) {
            if (!is_string($key)) {
                throw new LogicException(sprintf('Outbox payload field "%s" must have string keys.', $field));
            }

            $result[$key] = $item;
        }

        return $result;
    }
}
