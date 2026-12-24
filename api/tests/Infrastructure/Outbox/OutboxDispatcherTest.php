<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Outbox;

use App\Application\Enum\Outbox\OutboxTypeEnum;
use App\Application\Model\Outbox\OutboxIntentModel;
use App\Infrastructure\Outbox\OutboxDispatcher;
use App\Infrastructure\Outbox\OutboxHandlerInterface;
use LogicException;
use PHPUnit\Framework\TestCase;

final class OutboxDispatcherTest extends TestCase
{
    public function testDeliversIntentToHandlerRegisteredForItsType(): void
    {
        $first = new RecordingOutboxHandler([OutboxTypeEnum::UserRegistered, OutboxTypeEnum::UserUpdated]);
        $second = new RecordingOutboxHandler([OutboxTypeEnum::StoragePurge]);
        $dispatcher = new OutboxDispatcher([$first, $second]);
        $intent = new OutboxIntentModel('intent-1', OutboxTypeEnum::UserUpdated, '{}', 1);

        $dispatcher->deliver($intent);

        self::assertSame([$intent], $first->handled);
        self::assertSame([], $second->handled);
    }

    public function testRejectsDuplicateTypeOnConstruction(): void
    {
        $this->expectException(LogicException::class);

        new OutboxDispatcher([
            new RecordingOutboxHandler([OutboxTypeEnum::UserRegistered]),
            new RecordingOutboxHandler([OutboxTypeEnum::UserRegistered]),
        ]);
    }

    public function testRejectsTypeWithoutRegisteredHandler(): void
    {
        $dispatcher = new OutboxDispatcher([new RecordingOutboxHandler([OutboxTypeEnum::UserRegistered])]);

        $this->expectException(LogicException::class);
        $dispatcher->deliver(new OutboxIntentModel('intent-1', OutboxTypeEnum::StoragePurge, '{}', 1));
    }
}

final class RecordingOutboxHandler implements OutboxHandlerInterface
{
    /** @var list<OutboxIntentModel> */
    public array $handled = [];

    /**
     * @param list<OutboxTypeEnum> $types
     */
    public function __construct(
        private readonly array $types,
    ) {
    }

    public function types(): array
    {
        return $this->types;
    }

    public function handle(OutboxIntentModel $intent): void
    {
        $this->handled[] = $intent;
    }
}
