<?php

declare(strict_types=1);

namespace App\Tests\Application\Event\TaskGroup;

use App\Application\Event\TaskGroup\TaskGroupRecalculationByGroupIdsRequestedEvent;
use PHPUnit\Framework\TestCase;

final class TaskGroupRecalculationByGroupIdsRequestedEventTest extends TestCase
{
    private const ACCOUNT_ID = '01900000-0000-7000-8000-000000000001';

    public function testPayloadIsDeduplicatedAndSorted(): void
    {
        $event = new TaskGroupRecalculationByGroupIdsRequestedEvent(
            self::ACCOUNT_ID,
            ['group-2', 'group-1', 'group-2'],
        );

        self::assertSame(self::ACCOUNT_ID, $event->accountId);
        self::assertSame(['group-1', 'group-2'], $event->taskGroupIds);
    }

    public function testEmptyPayloadStaysEmpty(): void
    {
        $event = new TaskGroupRecalculationByGroupIdsRequestedEvent(self::ACCOUNT_ID, []);

        self::assertSame([], $event->taskGroupIds);
    }

    public function testArrayRoundTripKeepsAccountId(): void
    {
        $event = new TaskGroupRecalculationByGroupIdsRequestedEvent(self::ACCOUNT_ID, ['group-1']);
        $decoded = TaskGroupRecalculationByGroupIdsRequestedEvent::fromArray($event->toArray());

        self::assertSame(self::ACCOUNT_ID, $decoded->accountId);
        self::assertSame(['group-1'], $decoded->taskGroupIds);
    }
}
