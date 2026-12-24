<?php

declare(strict_types=1);

namespace App\Infrastructure\Outbox\Handler;

use App\Application\Enum\Outbox\OutboxTypeEnum;
use App\Application\Event\File\StoragePurgeEvent;
use App\Application\Model\Outbox\OutboxIntentModel;
use App\Application\Port\File\FileStorageInterface;
use App\Infrastructure\Outbox\OutboxHandlerInterface;
use App\Infrastructure\Outbox\OutboxPayloadMapper;
use LogicException;

/**
 * Deletes the object from storage (idempotent: a missing key is skipped).
 */
final readonly class StoragePurgeOutboxHandler implements OutboxHandlerInterface
{
    public function __construct(
        private OutboxPayloadMapper $payloadMapper,
        private FileStorageInterface $fileStorage,
    ) {
    }

    public function types(): array
    {
        return [OutboxTypeEnum::StoragePurge];
    }

    public function handle(OutboxIntentModel $intent): void
    {
        $event = $this->payloadMapper->decode(OutboxTypeEnum::StoragePurge, $intent->payload);

        if (!$event instanceof StoragePurgeEvent) {
            throw new LogicException('Storage purge payload must decode to StoragePurgeEvent.');
        }

        $this->fileStorage->delete($event->storageKey);
    }
}
