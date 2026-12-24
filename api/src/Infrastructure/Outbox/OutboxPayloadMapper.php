<?php

declare(strict_types=1);

namespace App\Infrastructure\Outbox;

use App\Application\Enum\Outbox\OutboxTypeEnum;
use App\Application\Event\File\FileDetachedEvent;
use App\Application\Event\File\StoragePurgeEvent;
use App\Application\Event\Task\TaskCreatedEvent;
use App\Application\Event\TaskGroup\TaskGroupRecalculationByGroupIdsRequestedEvent;
use App\Application\Event\TaskGroup\TaskGroupRecalculationByTaskRequestedEvent;
use App\Application\Event\User\UserRegisteredEvent;
use App\Application\Event\User\UserUpdatedEvent;
use InvalidArgumentException;
use JsonException;
use LogicException;
use stdClass;

/**
 * Maps an outbox contract type and its typed payload object to the stored
 * JSON payload and back. Each type has exactly one expected payload class
 * exposing its own `fromArray` / `toArray` contract.
 */
final class OutboxPayloadMapper
{
    public function encode(OutboxTypeEnum $type, object $payload): string
    {
        $data = match (true) {
            $type === OutboxTypeEnum::TaskCreated && $payload instanceof TaskCreatedEvent => $payload->toArray(),
            $type === OutboxTypeEnum::FileDetached && $payload instanceof FileDetachedEvent => $payload->toArray(),
            $type === OutboxTypeEnum::TaskGroupRecalculationByTaskRequested
                && $payload instanceof TaskGroupRecalculationByTaskRequestedEvent => $payload->toArray(),
            $type === OutboxTypeEnum::TaskGroupRecalculationByGroupIdsRequested
                && $payload instanceof TaskGroupRecalculationByGroupIdsRequestedEvent => $payload->toArray(),
            $type === OutboxTypeEnum::UserRegistered && $payload instanceof UserRegisteredEvent => $payload->toArray(),
            $type === OutboxTypeEnum::UserUpdated && $payload instanceof UserUpdatedEvent => $payload->toArray(),
            $type === OutboxTypeEnum::StoragePurge && $payload instanceof StoragePurgeEvent => $payload->toArray(),
            default => throw new LogicException(sprintf('Payload of class "%s" is not valid for outbox type "%s".', $payload::class, $type->value)),
        };

        return json_encode($data, JSON_THROW_ON_ERROR);
    }

    public function decode(OutboxTypeEnum $type, string $payload): object
    {
        $data = $this->decodeObject($payload);

        try {
            return match ($type) {
                OutboxTypeEnum::TaskCreated => TaskCreatedEvent::fromArray($data),
                OutboxTypeEnum::FileDetached => FileDetachedEvent::fromArray($data),
                OutboxTypeEnum::TaskGroupRecalculationByTaskRequested => TaskGroupRecalculationByTaskRequestedEvent::fromArray($data),
                OutboxTypeEnum::TaskGroupRecalculationByGroupIdsRequested => TaskGroupRecalculationByGroupIdsRequestedEvent::fromArray($data),
                OutboxTypeEnum::UserRegistered => UserRegisteredEvent::fromArray($data),
                OutboxTypeEnum::UserUpdated => UserUpdatedEvent::fromArray($data),
                OutboxTypeEnum::StoragePurge => StoragePurgeEvent::fromArray($data),
            };
        } catch (InvalidArgumentException $exception) {
            throw new LogicException(sprintf('Outbox payload is invalid for type "%s".', $type->value), 0, $exception);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeObject(string $payload): array
    {
        try {
            $decoded = json_decode($payload, false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new LogicException('Outbox payload is not valid JSON.', 0, $exception);
        }

        if (!$decoded instanceof stdClass) {
            throw new LogicException('Outbox payload must be a JSON object.');
        }

        /** @var array<string, mixed> $data */
        $data = get_object_vars($decoded);

        return $data;
    }
}
